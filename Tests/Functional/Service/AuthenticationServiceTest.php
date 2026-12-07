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

namespace Causal\IgLdapSsoAuth\Tests\Functional\Service;

use Causal\IgLdapSsoAuth\Library\Configuration;
use Causal\IgLdapSsoAuth\Service\AuthenticationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Functional test cases for class \Causal\IgLdapSsoAuth\Service\AuthenticationService.
 *
 * Only the paths that do not need a real LDAP server are covered here: the
 * decision matrix of authUser(), the early returns of getUser() and the
 * detection of the remote user (SSO).
 */
class AuthenticationServiceTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [
        'causal/ig_ldap_sso_auth',
    ];

    /** @var array<string, mixed> */
    private array $originalServer = [];

    /** @var array<string, mixed> */
    private array $originalConfiguration = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalServer = $_SERVER;
        unset($_SERVER['REMOTE_USER'], $_SERVER['REDIRECT_REMOTE_USER']);

        // Configuration keeps its state in static properties: save it and start clean
        foreach (['mode', 'fe', 'be', 'ldap', 'domains'] as $property) {
            $this->originalConfiguration[$property] = $this->configurationProperty($property)->getValue();
        }
        $this->configurationProperty('mode')->setValue(null, null);

        $this->configureExtension();
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->originalServer;
        foreach ($this->originalConfiguration as $property => $value) {
            $this->configurationProperty($property)->setValue(null, $value);
        }
        parent::tearDown();
    }

    #[Test]
    public function authUserIsNotResponsibleWhenLdapIsNotConfigured(): void
    {
        $subject = $this->createSubject('authUserFE', ['status' => 'login', 'uname' => 'newton', 'uident' => 'secret']);

        self::assertSame(AuthenticationService::STATUS_AUTHENTICATION_FAILURE_CONTINUE, $subject->authUser($this->ldapUser()));
    }

    #[Test]
    public function frontendUserWithoutLdapDnIsLeftToOtherServices(): void
    {
        $this->insertConfiguration();
        $subject = $this->createSubject('authUserFE', ['status' => 'login', 'uname' => 'local', 'uident' => 'secret']);

        $status = $subject->authUser(['username' => 'local']);

        self::assertSame(AuthenticationService::STATUS_AUTHENTICATION_FAILURE_CONTINUE, $status);
    }

    #[Test]
    #[DataProvider('modeProvider')]
    public function userImportedFromLdapIsAccepted(string $mode): void
    {
        $this->insertConfiguration();
        $subject = $this->createSubject($mode, ['status' => 'login', 'uname' => 'newton', 'uident' => 'secret']);

        $status = $subject->authUser($this->ldapUser(['tx_igldapssoauth_from' => 'ldap']));

        self::assertSame(AuthenticationService::STATUS_AUTHENTICATION_SUCCESS_BREAK, $status);
    }

    #[Test]
    public function frontendUserWithoutLdapOriginIsRejectedButOtherServicesMayContinue(): void
    {
        $this->insertConfiguration();
        $subject = $this->createSubject('authUserFE', ['status' => 'login', 'uname' => 'newton', 'uident' => 'secret']);

        $status = $subject->authUser($this->ldapUser());

        self::assertSame(AuthenticationService::STATUS_AUTHENTICATION_FAILURE_BREAK, $status);
    }

    #[Test]
    public function backendUsersAreRejectedWhenLdapDoesNotKnowThem(): void
    {
        $this->insertConfiguration();
        $subject = $this->createSubject('authUserBE', ['status' => 'login', 'uname' => 'local', 'uident' => 'secret']);

        // A local backend user (no LDAP DN): this service is responsible and fails, unless fail-safe
        self::assertSame(AuthenticationService::STATUS_AUTHENTICATION_FAILURE_BREAK, $subject->authUser(['username' => 'local']));
    }

    #[Test]
    public function backendFailsafeLetsOtherServicesAuthenticateLocalUsers(): void
    {
        $this->configureExtension(['BEfailsafe' => '1']);
        $this->insertConfiguration();
        $subject = $this->createSubject('authUserBE', ['status' => 'login', 'uname' => 'local', 'uident' => 'secret']);

        self::assertSame(AuthenticationService::STATUS_AUTHENTICATION_FAILURE_CONTINUE, $subject->authUser(['username' => 'local']));
        self::assertSame(AuthenticationService::STATUS_AUTHENTICATION_FAILURE_CONTINUE, $subject->authUser($this->ldapUser()));
    }

    #[Test]
    #[DataProvider('lockToDomainProvider')]
    public function lockToDomainIsEnforced(string $lockToDomain, int $expected): void
    {
        $this->insertConfiguration();
        $subject = $this->createSubject(
            'authUserFE',
            ['status' => 'login', 'uname' => 'newton', 'uident' => 'secret'],
            ['HTTP_HOST' => 'www.example.com']
        );

        $status = $subject->authUser($this->ldapUser(['tx_igldapssoauth_from' => 'ldap', 'lockToDomain' => $lockToDomain]));

        self::assertSame($expected, $status);
    }

    #[Test]
    public function singleSignOnAuthenticatesWithoutPassword(): void
    {
        $this->configureExtension(['enableFESSO' => '1']);
        $this->insertConfiguration();
        $_SERVER['REMOTE_USER'] = 'newton@EXAMPLE.COM';
        $subject = $this->createSubject('authUserFE', ['status' => '', 'uname' => '', 'uident' => '']);

        $status = $subject->authUser($this->ldapUser(['tx_igldapssoauth_from' => 'ldap']));

        self::assertSame(AuthenticationService::STATUS_AUTHENTICATION_SUCCESS_BREAK, $status);
    }

    #[Test]
    public function singleSignOnIsIgnoredWhenDisabled(): void
    {
        $this->insertConfiguration();
        $_SERVER['REMOTE_USER'] = 'newton@EXAMPLE.COM';
        $subject = $this->createSubject('authUserFE', ['status' => '', 'uname' => '', 'uident' => '']);

        $status = $subject->authUser($this->ldapUser(['tx_igldapssoauth_from' => 'ldap']));

        self::assertSame(AuthenticationService::STATUS_AUTHENTICATION_FAILURE_CONTINUE, $status);
    }

    #[Test]
    public function getUserDoesNothingWhenNotLoggingInWithoutSso(): void
    {
        $this->insertConfiguration();
        $subject = $this->createSubject('getUserFE', ['status' => '', 'uname' => '', 'uident' => '']);

        self::assertFalse($subject->getUser());
    }

    #[Test]
    #[DataProvider('modeProvider')]
    public function getUserSkipsLdapWhenNoConfigurationExistsForTheMode(string $mode): void
    {
        // Only a frontend configuration exists, but a backend login is attempted (and vice versa)
        $this->insertConfiguration($mode === 'getUserFE' ? ['fe_users_basedn' => ''] : ['be_users_basedn' => '']);
        $subject = $this->createSubject($mode, ['status' => 'login', 'uname' => 'newton', 'uident' => 'secret']);

        self::assertFalse($subject->getUser());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function modeProvider(): array
    {
        return [
            'frontend' => ['authUserFE'],
            'backend' => ['authUserBE'],
        ];
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function lockToDomainProvider(): array
    {
        return [
            'no lock' => ['', AuthenticationService::STATUS_AUTHENTICATION_SUCCESS_BREAK],
            'matching domain' => ['www.example.com', AuthenticationService::STATUS_AUTHENTICATION_SUCCESS_BREAK],
            'other domain' => ['intranet.example.com', AuthenticationService::STATUS_AUTHENTICATION_FAILURE_BREAK],
        ];
    }

    #[Test]
    public function remoteUserIsReadFromServerVariables(): void
    {
        $subject = $this->createSubject('getUserFE');

        self::assertNull($this->getRemoteUser($subject));

        $_SERVER['REDIRECT_REMOTE_USER'] = 'redirected';
        self::assertSame('redirected', $this->getRemoteUser($subject));

        $_SERVER['REMOTE_USER'] = 'direct';
        self::assertSame('direct', $this->getRemoteUser($subject), 'REMOTE_USER has precedence');
    }

    #[Test]
    public function remoteUserIsConvertedToUtf8(): void
    {
        $_SERVER['REMOTE_USER'] = mb_convert_encoding('Jörg', 'ISO-8859-1', 'UTF-8');

        self::assertSame('Jörg', $this->getRemoteUser($this->createSubject('getUserFE')));
    }

    /**
     * @param array<string, mixed> $login
     * @param array<string, mixed> $authInfo
     */
    private function createSubject(string $mode, array $login = [], array $authInfo = []): AuthenticationService
    {
        $subject = new AuthenticationService();
        $subject->mode = $mode;
        $subject->login = $login;
        $subject->authInfo = $authInfo + ['REMOTE_ADDR' => '127.0.0.1', 'REMOTE_HOST' => 'localhost', 'HTTP_HOST' => 'localhost'];
        $subject->db_user = ['username_column' => 'username'];

        return $subject;
    }

    /**
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    private function ldapUser(array $user = []): array
    {
        return $user + ['username' => 'newton', 'tx_igldapssoauth_dn' => 'uid=newton,dc=example,dc=com'];
    }

    /**
     * @param array<string, mixed> $values
     */
    private function configureExtension(array $values = []): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['ig_ldap_sso_auth'] = $values + [
            'enableFESSO' => '0',
            'enableBESSO' => '0',
            'BEfailsafe' => '0',
        ];
    }

    /**
     * @param array<string, mixed> $values
     */
    private function insertConfiguration(array $values = []): void
    {
        GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable('tx_igldapssoauth_config')
            ->insert('tx_igldapssoauth_config', $values + [
                'pid' => 0,
                'name' => 'Test',
                'sites' => '',
                'ldap_host' => 'ldap.example.com',
                'ldap_port' => 389,
                'ldap_binddn' => '',
                'fe_users_basedn' => 'dc=example,dc=com',
                'be_users_basedn' => 'dc=example,dc=com',
            ]);
    }

    private function getRemoteUser(AuthenticationService $subject): ?string
    {
        return (new \ReflectionMethod($subject, 'getRemoteUser'))->invoke($subject);
    }

    private function configurationProperty(string $name): \ReflectionProperty
    {
        return new \ReflectionProperty(Configuration::class, $name);
    }
}
