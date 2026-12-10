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

use Causal\IgLdapSsoAuth\Command\ImportUsers;
use Causal\IgLdapSsoAuth\Domain\Repository\ConfigurationRepository;
use Causal\IgLdapSsoAuth\Tests\Functional\AbstractLdapFunctionalTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Functional test cases for the command \Causal\IgLdapSsoAuth\Command\ImportUsers,
 * against an in-memory directory.
 */
class ImportUsersTest extends AbstractLdapFunctionalTestCase
{
    private int $peopleConfigurationUid;

    private int $staffConfigurationUid;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory
            ->addEntry(['dn' => 'uid=newton,ou=people,dc=example,dc=com', 'cn' => 'Isaac Newton', 'sn' => 'Newton', 'mail' => 'newton@example.com'])
            ->addEntry(['dn' => 'uid=tesla,ou=staff,dc=example,dc=com', 'cn' => 'Nikola Tesla', 'sn' => 'Tesla', 'mail' => 'tesla@example.com']);

        $this->createAuthenticationService();
        $this->peopleConfigurationUid = $this->insertConfiguration([
            'name' => 'People',
        ])->getUid();
        $this->staffConfigurationUid = $this->insertConfiguration([
            'name' => 'Staff',
            'fe_users_basedn' => 'ou=staff,dc=example,dc=com',
        ])->getUid();
    }

    #[Test]
    public function configurationGivenAsUidIsTheOnlyOneProcessed(): void
    {
        $tester = $this->createTester();

        $exitCode = $tester->execute(['configuration' => (string)$this->staffConfigurationUid, '--context' => 'fe']);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertIsArray($this->fetchRecord('fe_users', 'tesla'));
        self::assertFalse($this->fetchRecord('fe_users', 'newton'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function allConfigurationsArguments(): array
    {
        return [
            '"all"' => ['all'],
            '"ALL"' => ['ALL'],
            '"0"' => ['0'],
        ];
    }

    #[Test]
    #[DataProvider('allConfigurationsArguments')]
    public function allConfigurationsAreProcessed(string $argument): void
    {
        $tester = $this->createTester();

        $exitCode = $tester->execute(['configuration' => $argument, '--context' => 'fe']);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertIsArray($this->fetchRecord('fe_users', 'newton'));
        self::assertIsArray($this->fetchRecord('fe_users', 'tesla'));
        self::assertStringContainsString('People', $tester->getDisplay());
        self::assertStringContainsString('Staff', $tester->getDisplay());
    }

    #[Test]
    public function disabledAndDeletedConfigurationsAreIgnoredWhenProcessingAllConfigurations(): void
    {
        $this->directory
            ->addEntry(['dn' => 'uid=hidden,ou=hidden,dc=example,dc=com', 'cn' => 'Hidden', 'sn' => 'Hidden', 'mail' => 'hidden@example.com'])
            ->addEntry(['dn' => 'uid=removed,ou=removed,dc=example,dc=com', 'cn' => 'Removed', 'sn' => 'Removed', 'mail' => 'removed@example.com']);
        $hiddenUid = $this->insertConfiguration(['name' => 'Hidden', 'fe_users_basedn' => 'ou=hidden,dc=example,dc=com'])->getUid();
        $removedUid = $this->insertConfiguration(['name' => 'Removed', 'fe_users_basedn' => 'ou=removed,dc=example,dc=com'])->getUid();
        $connection = GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('tx_igldapssoauth_config');
        $connection->update('tx_igldapssoauth_config', ['hidden' => 1], ['uid' => $hiddenUid]);
        $connection->update('tx_igldapssoauth_config', ['deleted' => 1], ['uid' => $removedUid]);
        $tester = $this->createTester();

        $exitCode = $tester->execute(['configuration' => 'all', '--context' => 'fe']);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertIsArray($this->fetchRecord('fe_users', 'newton'));
        self::assertFalse($this->fetchRecord('fe_users', 'hidden'));
        self::assertFalse($this->fetchRecord('fe_users', 'removed'));
    }

    #[Test]
    public function failingConfigurationDoesNotPreventOthersFromBeingProcessed(): void
    {
        // No user in this directory below the base DN: considered as a failure
        $this->insertConfiguration([
            'name' => 'Empty',
            'fe_users_basedn' => 'ou=nobody,dc=example,dc=com',
            'sorting' => 1,
        ]);
        $tester = $this->createTester();

        $exitCode = $tester->execute(['configuration' => 'all', '--context' => 'fe']);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertIsArray($this->fetchRecord('fe_users', 'newton'));
        self::assertIsArray($this->fetchRecord('fe_users', 'tesla'));
    }

    #[Test]
    public function unknownConfigurationFails(): void
    {
        $tester = $this->createTester();

        $exitCode = $tester->execute(['configuration' => '9999', '--context' => 'fe']);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('Unknown configuration: 9999', $tester->getDisplay());
        self::assertFalse($this->fetchRecord('fe_users', 'newton'));
    }

    #[Test]
    public function allConfigurationsWithoutAnyConfigurationSucceeds(): void
    {
        GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable('tx_igldapssoauth_config')
            ->truncate('tx_igldapssoauth_config');
        $tester = $this->createTester();

        $exitCode = $tester->execute(['configuration' => 'all']);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('There is no LDAP configuration to process', $tester->getDisplay());
    }

    private function createTester(): CommandTester
    {
        $command = new ImportUsers(GeneralUtility::makeInstance(ConfigurationRepository::class), new NullLogger());

        return new CommandTester($command);
    }
}
