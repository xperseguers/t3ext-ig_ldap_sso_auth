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

namespace Causal\IgLdapSsoAuth\Tests\Functional;

use Causal\IgLdapSsoAuth\Domain\Model\Configuration as ConfigurationModel;
use Causal\IgLdapSsoAuth\Domain\Repository\ConfigurationRepository;
use Causal\IgLdapSsoAuth\Library\Authentication;
use Causal\IgLdapSsoAuth\Library\Configuration;
use Causal\IgLdapSsoAuth\Library\Ldap;
use Causal\IgLdapSsoAuth\Service\AuthenticationService;
use Causal\IgLdapSsoAuth\Tests\Support\FakeLdapUtility;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Frontend\ContentObject\RegisterStack;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Base class for functional tests running the extension against an in-memory LDAP
 * directory (see {@see FakeLdapUtility}).
 *
 * The extension keeps a lot of state in static properties and creates its LDAP
 * connections through GeneralUtility::makeInstance(): this class queues the fake
 * connection for those calls and restores the static state after each test.
 */
abstract class AbstractLdapFunctionalTestCase extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [
        'causal/ig_ldap_sso_auth',
    ];

    protected FakeLdapUtility $directory;

    /** @var array<class-string, array<string, mixed>> */
    private array $originalStaticState = [];

    /** @var array<string, mixed> */
    private array $originalServer = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalServer = $_SERVER;
        unset($_SERVER['REMOTE_USER'], $_SERVER['REDIRECT_REMOTE_USER']);

        $this->originalStaticState = [
            Configuration::class => $this->readStatic(Configuration::class, ['mode', 'fe', 'be', 'ldap', 'domains', 'configuration']),
            Authentication::class => $this->readStatic(Authentication::class, ['config', 'lastAuthenticationDiagnostic', 'authenticationService']),
            Ldap::class => $this->readStatic(Ldap::class, ['instances']),
        ];
        $this->writeStatic(Ldap::class, ['instances' => []]);
        $this->writeStatic(Authentication::class, ['config' => null, 'lastAuthenticationDiagnostic' => '', 'authenticationService' => null]);

        $this->configureExtension();
        $this->setUpFrontendEnvironment();
        if ($this->usesFakeDirectory()) {
            $this->installDirectory(new FakeLdapUtility());
        }
    }

    protected function tearDown(): void
    {
        GeneralUtility::purgeInstances();
        foreach ($this->originalStaticState as $class => $values) {
            $this->writeStatic($class, $values);
        }
        $_SERVER = $this->originalServer;

        parent::tearDown();
    }

    /**
     * Returns whether the extension should talk to the in-memory directory (default) or
     * to a real LDAP server (override to return false, see Build/openldap).
     */
    protected function usesFakeDirectory(): bool
    {
        return true;
    }

    /**
     * Makes the extension talk to the given directory (done once in setUp()).
     */
    private function installDirectory(FakeLdapUtility $directory): void
    {
        $this->directory = $directory;

        // Every makeInstance(Ldap::class) consumes one queued instance
        $ldap = new Ldap($directory);
        for ($i = 0; $i < 50; $i++) {
            GeneralUtility::addInstance(Ldap::class, $ldap);
        }
    }

    /**
     * Sets the extension configuration (Settings > Extension Configuration).
     *
     * @param array<string, mixed> $values
     */
    protected function configureExtension(array $values = []): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['ig_ldap_sso_auth'] = $values + [
            'enableFELDAPAuthentication' => '1',
            'enableBELDAPAuthentication' => '1',
            'enableFESSO' => '0',
            'enableBESSO' => '0',
            'forceLowerCaseUsername' => '0',
            'BEfailsafe' => '0',
        ];
    }

    /**
     * Inserts an LDAP configuration record (with usable defaults for users) and returns it.
     *
     * @param array<string, mixed> $values Database columns of tx_igldapssoauth_config
     */
    protected function insertConfiguration(array $values = []): ConfigurationModel
    {
        $connection = GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('tx_igldapssoauth_config');
        $connection->insert('tx_igldapssoauth_config', $values + [
            'pid' => 0,
            'name' => 'Test',
            'sites' => '',
            'ldap_host' => 'ldap.example.com',
            'ldap_port' => 389,
            'ldap_binddn' => '',
            'fe_users_basedn' => 'ou=people,dc=example,dc=com',
            'fe_users_filter' => '(uid={USERNAME})',
            'fe_users_mapping' => "pid = 0\nusername = <uid>\nemail = <mail>\nname = <cn>\nlast_name = <sn>",
            'fe_groups_basedn' => '',
            'fe_groups_filter' => '',
            'fe_groups_mapping' => '',
            'be_users_basedn' => 'ou=people,dc=example,dc=com',
            'be_users_filter' => '(uid={USERNAME})',
            'be_users_mapping' => "pid = 0\nusername = <uid>\nemail = <mail>\nrealName = <cn>",
        ]);
        $uid = (int)$connection->lastInsertId();

        return $this->getConfiguration($uid);
    }

    protected function getConfiguration(int $uid): ConfigurationModel
    {
        $configuration = GeneralUtility::makeInstance(ConfigurationRepository::class)->findByUid($uid);
        self::assertInstanceOf(ConfigurationModel::class, $configuration);

        return $configuration;
    }

    /**
     * Initializes the static configuration for the given mode, as the authentication
     * service does before authenticating a user.
     */
    protected function initializeConfiguration(ConfigurationModel $configuration, string $mode = 'fe'): void
    {
        Configuration::initialize($mode, $configuration);
        Authentication::initializeConfiguration();
    }

    /**
     * Creates the authentication service and registers it in Authentication, as the
     * authentication chain does when it loads the service.
     *
     * @param array<string, mixed> $login
     */
    protected function createAuthenticationService(string $mode = 'FE', array $login = []): AuthenticationService
    {
        $service = new AuthenticationService();
        $service->mode = 'authUser' . $mode;
        $service->login = $login;
        $service->authInfo = [
            'loginType' => $mode,
            'db_user' => ['table' => $mode === 'FE' ? 'fe_users' : 'be_users', 'username_column' => 'username'],
            'db_groups' => ['table' => $mode === 'FE' ? 'fe_groups' : 'be_groups'],
            'REMOTE_ADDR' => '127.0.0.1',
            'REMOTE_HOST' => 'localhost',
            'HTTP_HOST' => 'localhost',
        ];
        $service->db_user = $service->authInfo['db_user'];

        return $service;
    }

    /**
     * @return array<string, mixed>|false
     */
    protected function fetchRecord(string $table, string $username): array|false
    {
        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable($table);
        $queryBuilder->getRestrictions()->removeAll();

        return $queryBuilder
            ->select('*')
            ->from($table)
            ->where($queryBuilder->expr()->eq($table === 'fe_groups' || $table === 'be_groups' ? 'title' : 'username', $queryBuilder->createNamedParameter($username)))
            ->executeQuery()
            ->fetchAssociative();
    }

    private function setUpFrontendEnvironment(): void
    {
        // TYPO3 v12 needs a site to bootstrap the lightweight frontend controller used for stdWrap
        $sitePath = $this->instancePath . '/typo3conf/sites/test';
        GeneralUtility::mkdir_deep($sitePath);
        file_put_contents($sitePath . '/config.yaml', "rootPageId: 1\nbase: 'https://example.com/'\nlanguages:\n  -\n    languageId: 0\n    title: English\n    locale: en_US.UTF-8\n    base: /\n");

        // Nested content objects (e.g., "split") require a PSR-7 request
        $request = (new ServerRequest('https://example.com/', 'GET'))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_FE);
        if (class_exists(RegisterStack::class)) {
            $request = $request->withAttribute('frontend.register.stack', new RegisterStack());
        }
        $GLOBALS['TYPO3_REQUEST'] = $request;
    }

    /**
     * @param class-string $class
     * @param list<string> $properties
     * @return array<string, mixed>
     */
    private function readStatic(string $class, array $properties): array
    {
        $values = [];
        foreach ($properties as $property) {
            $values[$property] = (new \ReflectionProperty($class, $property))->getValue();
        }

        return $values;
    }

    /**
     * @param class-string $class
     * @param array<string, mixed> $values
     */
    private function writeStatic(string $class, array $values): void
    {
        foreach ($values as $property => $value) {
            (new \ReflectionProperty($class, $property))->setValue(null, $value);
        }
    }
}
