<?php

/*
 * This file is part of the TYPO3 CMS project.
 *
 * It is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License, either version 2
 * of the License, or any later version.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 *
 * The TYPO3 project - inspiring people to share!
 */

namespace Causal\IgLdapSsoAuth\Tests\Functional\Command;

namespace Causal\IgLdapSsoAuth\Tests\Functional\EventListener;

use Causal\IgLdapSsoAuth\Domain\Repository\ConfigurationRepository;
use Causal\IgLdapSsoAuth\EventListener\SudoModeVerifyEventListener;
use Causal\IgLdapSsoAuth\Tests\Functional\AbstractLdapFunctionalTestCase;
use PHPUnit\Framework\Attributes\Test;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\AbstractLogger;
use TYPO3\CMS\Backend\Security\SudoMode\Access\AccessClaim;
use TYPO3\CMS\Backend\Security\SudoMode\Event\SudoModeVerifyEvent;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Functional test cases for the verification of the sudo mode password against LDAP
 * by \Causal\IgLdapSsoAuth\EventListener\SudoModeVerifyEventListener, using an
 * in-memory directory.
 */
class SudoModeVerifyEventListenerTest extends AbstractLdapFunctionalTestCase
{
    /** @var list<string> */
    private array $errors = [];

    private mixed $originalBackendUser = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalBackendUser = $GLOBALS['BE_USER'] ?? null;
        $backendUser = new BackendUserAuthentication();
        $backendUser->user = ['uid' => 1, 'username' => 'newton'];
        $GLOBALS['BE_USER'] = $backendUser;

        $this->directory->addEntry([
            'dn' => 'uid=newton,ou=people,dc=example,dc=com',
            'cn' => 'Isaac Newton',
            'sn' => 'Newton',
            'mail' => 'newton@example.com',
            'userPassword' => 'gravity',
        ]);
    }

    protected function tearDown(): void
    {
        $GLOBALS['BE_USER'] = $this->originalBackendUser;
        parent::tearDown();
    }

    #[Test]
    public function correctPasswordIsVerified(): void
    {
        $this->insertConfiguration();

        $event = $this->dispatch('gravity');

        self::assertTrue($event->isVerified());
    }

    #[Test]
    public function wrongPasswordIsNotVerified(): void
    {
        $this->insertConfiguration();

        self::assertFalse($this->dispatch('wrong')->isVerified());
    }

    #[Test]
    public function everyConfigurationIsConsidered(): void
    {
        // The user is known to the first configuration only
        $this->insertConfiguration(['name' => 'People']);
        $this->insertConfiguration(['name' => 'Other', 'be_users_basedn' => 'ou=other,dc=example,dc=com']);

        self::assertTrue($this->dispatch('gravity')->isVerified());
    }

    #[Test]
    public function userKnownToTheLastConfigurationOnlyIsVerified(): void
    {
        $this->insertConfiguration(['name' => 'Other', 'be_users_basedn' => 'ou=other,dc=example,dc=com']);
        $this->insertConfiguration(['name' => 'People']);

        self::assertTrue($this->dispatch('gravity')->isVerified());
    }

    #[Test]
    public function configurationWithoutBackendUsersIsSkipped(): void
    {
        $this->insertConfiguration(['be_users_basedn' => '', 'be_users_filter' => '']);

        self::assertFalse($this->dispatch('gravity')->isVerified());
        self::assertSame([], $this->directory->getSearches());
    }

    #[Test]
    public function installToolPasswordIsNotCheckedAgainstLdap(): void
    {
        $this->insertConfiguration();

        self::assertFalse($this->dispatch('gravity', true)->isVerified());
        self::assertSame([], $this->directory->getSearches());
    }

    #[Test]
    public function passwordIsNotCheckedAgainstLdapWhenUsingBackendSso(): void
    {
        $this->configureExtension(['enableBESSO' => '1']);
        $this->insertConfiguration();

        self::assertFalse($this->dispatch('gravity')->isVerified());
        self::assertSame([], $this->directory->getSearches());
    }

    #[Test]
    public function nothingIsVerifiedWithoutBackendUser(): void
    {
        $GLOBALS['BE_USER'] = null;
        $this->insertConfiguration();

        self::assertFalse($this->dispatch('gravity')->isVerified());
    }

    #[Test]
    public function unavailableLdapServerIsNotVerified(): void
    {
        $this->insertConfiguration();
        $this->directory->setReachable(false);

        $event = $this->dispatch('gravity');

        self::assertFalse($event->isVerified());
    }

    #[Test]
    public function exceptionWhileVerifyingIsLoggedAndDoesNotBreakVerification(): void
    {
        $this->insertConfiguration();
        $this->insertConfiguration(['name' => 'Fallback']);
        // The (fake) directory cannot be queried anymore
        $this->directory->failOnSearch(new \RuntimeException('LDAP is down'));

        $event = $this->dispatch('gravity');

        self::assertFalse($event->isVerified());
        self::assertCount(2, $this->errors);
        self::assertStringContainsString('LDAP is down', $this->errors[0]);
    }

    #[Test]
    public function listenerIsRegisteredInTheEventDispatcher(): void
    {
        $this->insertConfiguration();
        $claim = (new \ReflectionClass(AccessClaim::class))->newInstanceWithoutConstructor();

        $event = $this->get(EventDispatcherInterface::class)->dispatch(new SudoModeVerifyEvent($claim, 'gravity', false));

        self::assertTrue($event->isVerified());
    }

    private function dispatch(string $password, bool $useInstallToolPassword = false): SudoModeVerifyEvent
    {
        $logger = new class ($this->errors) extends AbstractLogger {
            /** @param list<string> $errors */
            public function __construct(private array &$errors) {}

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if ($level === 'error') {
                    $this->errors[] = (string)$message;
                }
            }
        };
        $listener = new SudoModeVerifyEventListener(
            GeneralUtility::makeInstance(ConfigurationRepository::class),
            GeneralUtility::makeInstance(ExtensionConfiguration::class),
            $logger
        );
        $claim = (new \ReflectionClass(AccessClaim::class))->newInstanceWithoutConstructor();
        $event = new SudoModeVerifyEvent($claim, $password, $useInstallToolPassword);

        $listener($event);

        return $event;
    }
}
