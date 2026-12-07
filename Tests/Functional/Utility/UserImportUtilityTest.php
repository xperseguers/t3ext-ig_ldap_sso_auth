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

namespace Causal\IgLdapSsoAuth\Tests\Functional\Utility;

use Causal\IgLdapSsoAuth\Domain\Model\Configuration as ConfigurationModel;
use Causal\IgLdapSsoAuth\Library\Configuration;
use Causal\IgLdapSsoAuth\Library\Ldap;
use Causal\IgLdapSsoAuth\Utility\LdapUtility;
use Causal\IgLdapSsoAuth\Utility\UserImportUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Functional test cases for class \Causal\IgLdapSsoAuth\Utility\UserImportUtility.
 *
 * import() is not covered here as it needs a real LDAP connection to resolve groups.
 */
class UserImportUtilityTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [
        'causal/ig_ldap_sso_auth',
    ];

    /** @var array<string, mixed> */
    private array $originalConfiguration = [];

    /** @var list<array{string|null, string|null, array<int, string>}> */
    private array $searches = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Configuration keeps its state in static properties: save it and start clean
        foreach (['mode', 'fe', 'be', 'ldap', 'domains', 'configuration'] as $property) {
            $this->originalConfiguration[$property] = $this->configurationProperty($property)->getValue();
        }
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['ig_ldap_sso_auth'] = [];
    }

    protected function tearDown(): void
    {
        foreach ($this->originalConfiguration as $property => $value) {
            $this->configurationProperty($property)->setValue(null, $value);
        }
        parent::tearDown();
    }

    #[Test]
    #[DataProvider('contextProvider')]
    public function contextDeterminesTheTables(string $context, string $expectedContext, string $expectedTable): void
    {
        $subject = new UserImportUtility($this->createConfiguration(), $context);

        self::assertSame($expectedContext, $subject->getContext());
        self::assertSame($expectedTable, $subject->getUserTable());
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function contextProvider(): array
    {
        return [
            'frontend' => ['fe', 'fe', 'fe_users'],
            'backend' => ['be', 'be', 'be_users'],
            'context is case-insensitive' => ['BE', 'be', 'be_users'],
        ];
    }

    #[Test]
    public function configurationOfTheContextIsExposed(): void
    {
        $subject = new UserImportUtility($this->createConfiguration(), 'fe');

        $configuration = $subject->getConfiguration();

        self::assertSame('ou=people,dc=example,dc=com', $configuration['users']['basedn']);
        self::assertSame('(uid=*)', $configuration['users']['filter']);
    }

    #[Test]
    public function fetchLdapUsersReturnsNothingWithoutLdapInstance(): void
    {
        $subject = new UserImportUtility($this->createConfiguration(), 'fe');

        self::assertSame([], $subject->fetchLdapUsers());
    }

    #[Test]
    public function fetchLdapUsersReturnsNothingWithoutBaseDn(): void
    {
        $subject = new UserImportUtility($this->createConfiguration(['frontendUsersBaseDn' => '']), 'fe');
        $ldap = $this->createLdap([['count' => 1, 0 => ['dn' => 'uid=a']]]);

        self::assertSame([], $subject->fetchLdapUsers(false, $ldap));
        self::assertSame([], $this->searches);
    }

    #[Test]
    public function fetchLdapUsersSearchesWithTheConfiguredBaseDnAndFilter(): void
    {
        $subject = new UserImportUtility($this->createConfiguration(), 'fe');
        $ldap = $this->createLdap([['count' => 2, 0 => ['dn' => 'uid=a'], 1 => ['dn' => 'uid=b']]]);

        $users = $subject->fetchLdapUsers(false, $ldap);

        self::assertSame([['dn' => 'uid=a'], ['dn' => 'uid=b']], $users, 'The "count" entry is removed');
        self::assertCount(1, $this->searches);
        self::assertSame('ou=people,dc=example,dc=com', $this->searches[0][0]);
        self::assertSame('(uid=*)', $this->searches[0][1]);
    }

    #[Test]
    public function fetchLdapUsersOnlyRequestsAttributesUsedByTheMapping(): void
    {
        $subject = new UserImportUtility($this->createConfiguration(), 'fe');
        $ldap = $this->createLdap([['count' => 0]]);

        $subject->fetchLdapUsers(false, $ldap);

        $attributes = $this->searches[0][2];
        self::assertContains('mail', $attributes);
        self::assertContains('sn', $attributes);
        self::assertNotContains('telephoneNumber', $attributes);
    }

    #[Test]
    public function fetchLdapUsersRequestsEveryAttributeForExtendedMappings(): void
    {
        $mapping = "username = <uid>\nemail = <mail>\nemail.wrap = |";
        $subject = new UserImportUtility($this->createConfiguration(['frontendUsersMapping' => $mapping]), 'fe');
        $ldap = $this->createLdap([['count' => 0]]);

        $subject->fetchLdapUsers(false, $ldap);

        self::assertSame([], $this->searches[0][2], 'An empty list means "all attributes"');
    }

    #[Test]
    public function hasMoreLdapUsersIsFalseWithoutLdapInstance(): void
    {
        $subject = new UserImportUtility($this->createConfiguration(), 'fe');

        self::assertFalse($subject->hasMoreLdapUsers());
    }

    #[Test]
    public function disableUsersOnlyAffectsUsersOfTheConfiguration(): void
    {
        $this->insertFrontendUser('mine', 1);
        $this->insertFrontendUser('also-mine', 1);
        $this->insertFrontendUser('already-disabled', 1, ['disable' => 1]);
        $this->insertFrontendUser('foreign', 2);
        $subject = new UserImportUtility($this->createConfiguration(), 'fe');

        $uids = $subject->disableUsers();

        self::assertCount(2, $uids, 'Already disabled users are not reported');
        self::assertSame(['already-disabled' => 1, 'also-mine' => 1, 'foreign' => 0, 'mine' => 1], $this->fetchColumnByUsername('disable'));
    }

    #[Test]
    public function deleteUsersOnlyAffectsUsersOfTheConfiguration(): void
    {
        $this->insertFrontendUser('mine', 1);
        $this->insertFrontendUser('already-deleted', 1, ['deleted' => 1]);
        $this->insertFrontendUser('foreign', 2);
        $subject = new UserImportUtility($this->createConfiguration(), 'fe');

        $uids = $subject->deleteUsers();

        self::assertCount(1, $uids);
        self::assertSame(['already-deleted' => 1, 'foreign' => 0, 'mine' => 1], $this->fetchColumnByUsername('deleted'));
    }

    /**
     * @param array<string, mixed> $overrides Values for the configuration model, keyed by property name
     */
    private function createConfiguration(array $overrides = []): ConfigurationModel
    {
        $values = $overrides + [
            'frontendUsersBaseDn' => 'ou=people,dc=example,dc=com',
            'frontendUsersFilter' => '(uid=*)',
            'frontendUsersMapping' => "username = <uid>\nemail = <mail>\nlast_name = <sn>",
        ];

        $configuration = new ConfigurationModel();
        $configuration->setUid(1);
        foreach ($values as $property => $value) {
            $configuration->{'set' . ucfirst($property)}($value);
        }

        return $configuration;
    }

    /**
     * @param array<int, array<int|string, mixed>> $results Results returned by consecutive searches
     */
    private function createLdap(array $results): Ldap
    {
        $this->searches = [];
        $current = [];

        $ldapUtility = self::createStub(LdapUtility::class);
        $ldapUtility->method('search')->willReturnCallback(
            function (?string $baseDn, ?string $filter, array $attributes) use (&$current, &$results): bool {
                $this->searches[] = [$baseDn, $filter, $attributes];
                $current = array_shift($results) ?? [];

                return $current !== [];
            }
        );
        $ldapUtility->method('getEntries')->willReturnCallback(function () use (&$current): array {
            return $current;
        });

        return new Ldap($ldapUtility);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function insertFrontendUser(string $username, int $configurationUid, array $values = []): void
    {
        GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable('fe_users')
            ->insert('fe_users', $values + [
                'pid' => 0,
                'username' => $username,
                'tx_igldapssoauth_id' => $configurationUid,
            ]);
    }

    /**
     * @return array<string, int>
     */
    private function fetchColumnByUsername(string $column): array
    {
        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('fe_users');
        $queryBuilder->getRestrictions()->removeAll();
        $rows = $queryBuilder
            ->select('username', $column)
            ->from('fe_users')
            ->executeQuery()
            ->fetchAllAssociative();
        $result = array_column($rows, $column, 'username');
        ksort($result);

        return array_map(intval(...), $result);
    }

    private function configurationProperty(string $name): \ReflectionProperty
    {
        return new \ReflectionProperty(Configuration::class, $name);
    }
}
