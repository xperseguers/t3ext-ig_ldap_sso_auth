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

namespace Causal\IgLdapSsoAuth\Tests\Functional\OpenLdap;

use Causal\IgLdapSsoAuth\Command\ImportUsers;
use Causal\IgLdapSsoAuth\Domain\Repository\ConfigurationRepository;
use Causal\IgLdapSsoAuth\Tests\Functional\AbstractLdapFunctionalTestCase;
use Causal\IgLdapSsoAuth\Tests\Support\OpenLdapTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Functional test cases for the import of backend users and of their groups when group
 * membership is expressed with aliases, against a real OpenLDAP server (see Build/openldap)
 * and the configuration described in issue #231:
 *
 *     ou=WWW,ou=IT-Services,dc=example,dc=com
 *     ├─ ou=group1/ou=typo3/ou=be/cn=John Doe (alias of cn=John Doe,ou=people,...)
 *     └─ ou=group2/ou=typo3/ou=be/cn=John Doe, cn=Jimmy Newtron (aliases)
 *
 * IMPORTANT: these tests document the CURRENT behavior, which is the problem reported in
 * that issue. They are expected to be adapted along with the fix of each problem.
 */
#[Group('openldap')]
class AliasGroupsTest extends AbstractLdapFunctionalTestCase
{
    use OpenLdapTestTrait;

    private const GROUPS_FILTER = '(&(objectClass=alias)(aliasedObjectName={USERDN})(ou:dn:=typo3)(ou:dn:=be))';

    /** Mapping as in the issue: the group is named after the "ou" of the DN of the alias */
    private const REPORTED_GROUPS_MAPPING = <<<'TYPOSCRIPT'
pid = 0
tx_igldapssoauth_dn {
  data = field:dn
  replacement.10 {
    search = #cn=.+,ou=be,ou=typo3,(ou=.+)#
    replace = ${1}
    useRegExp = 1
  }
}
title {
  data = field:dn
  replacement.10 {
    search = #(cn=.+,ou=be,ou=typo3,)?ou=(.+),ou=WWW,ou=IT-Services,dc=example,dc=com#
    replace = ${2}
    useRegExp = 1
  }
}
TYPOSCRIPT;

    protected function usesFakeDirectory(): bool
    {
        return false;
    }

    public static function setUpBeforeClass(): void
    {
        static::skipUnlessOpenLdapIsAvailable();
        parent::setUpBeforeClass();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->createAuthenticationService('BE');
    }

    #[Test]
    public function usersAreImportedFromTheDirectoryOfTheIssue(): void
    {
        $this->insertAliasConfiguration("pid = 0\ntitle = <cn>");

        self::assertSame(Command::SUCCESS, $this->import());

        $john = $this->fetchRecord('be_users', 'jdoe');
        self::assertIsArray($john);
        self::assertSame('John Doe', $john['realName']);
        self::assertSame('jdoe@example.com', $john['email']);
        self::assertIsArray($this->fetchRecord('be_users', 'jnewtron'));
        self::assertIsArray($this->fetchRecord('be_users', 'jroe'));
    }

    #[Test]
    public function aGroupIsCreatedPerAliasWhenTheGroupIsIdentifiedByTheDnOfTheAlias(): void
    {
        $this->insertAliasConfiguration("pid = 0\ntitle = <cn>\ntx_igldapssoauth_dn {\n  data = field:dn\n}");

        self::assertSame(Command::SUCCESS, $this->import());

        // Named after the user (the member), not after the group the user belongs to
        self::assertSame(
            [
                'cn=Jimmy Newtron,ou=be,ou=typo3,ou=group2,ou=WWW,ou=IT-Services,dc=example,dc=com' => 'Jimmy Newtron',
                'cn=John Doe,ou=be,ou=typo3,ou=group1,ou=WWW,ou=IT-Services,dc=example,dc=com' => 'John Doe',
                'cn=John Doe,ou=be,ou=typo3,ou=group2,ou=WWW,ou=IT-Services,dc=example,dc=com' => 'John Doe',
            ],
            $this->getGroups()
        );
        self::assertCount(2, GeneralUtility::intExplode(',', $this->fetchRecord('be_users', 'jdoe')['usergroup']));
    }

    #[Test]
    public function repeatingTheImportDoesNotCreateGroupsAgainWhenTheDnOfTheAliasIsUsed(): void
    {
        $this->insertAliasConfiguration("pid = 0\ntitle = <cn>\ntx_igldapssoauth_dn {\n  data = field:dn\n}");

        $this->import();
        $this->import();

        self::assertCount(3, $this->getGroupRecords());
    }

    #[Test]
    public function groupsNamedAfterTheGroupDnAreDuplicatedPerMember(): void
    {
        $this->insertAliasConfiguration(self::REPORTED_GROUPS_MAPPING);

        self::assertSame(Command::SUCCESS, $this->import());

        // Two groups in LDAP but three groups in TYPO3: "group2" exists once per member
        $titles = array_column($this->getGroupRecords(), 'title');
        sort($titles);
        self::assertSame(['group1', 'group2', 'group2'], $titles);
        self::assertSame(
            ['ou=group1,ou=WWW,ou=IT-Services,dc=example,dc=com', 'ou=group2,ou=WWW,ou=IT-Services,dc=example,dc=com'],
            array_values(array_unique(array_column($this->getGroupRecords(), 'tx_igldapssoauth_dn')))
        );
    }

    #[Test]
    public function existingGroupsAreNotRecognizedWhenRepeatingTheImportWithMappedGroupDn(): void
    {
        $this->insertAliasConfiguration(self::REPORTED_GROUPS_MAPPING);

        $this->import();
        self::assertCount(3, $this->getGroupRecords());
        $this->import();

        // The groups are looked up with the DN of the alias, before the mapping computes the DN of the group:
        // new groups are created on each import and the users are assigned to them
        self::assertCount(6, $this->getGroupRecords());
    }

    private function insertAliasConfiguration(string $groupsMapping): void
    {
        $this->insertConfiguration([
            'ldap_host' => $this->getOpenLdapHost(),
            'ldap_port' => $this->getOpenLdapPort(),
            'ldap_binddn' => 'cn=reader,dc=example,dc=com',
            'ldap_password' => 'reader',
            'be_users_basedn' => 'ou=People,dc=example,dc=com',
            'be_users_filter' => '(&(objectClass=shadowAccount)(uid={USERNAME}))',
            'be_users_mapping' => "pid = 0\nrealName = <displayname>\nemail = <mail>\nusername = <uid>",
            'be_groups_basedn' => 'ou=WWW,ou=IT-Services,dc=example,dc=com',
            'be_groups_filter' => self::GROUPS_FILTER,
            'be_groups_mapping' => $groupsMapping,
        ]);
    }

    private function import(): int
    {
        $command = new ImportUsers(GeneralUtility::makeInstance(ConfigurationRepository::class), new NullLogger());

        return (new CommandTester($command))->execute(['configuration' => 'all', '--context' => 'be']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function getGroupRecords(): array
    {
        return GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable('be_groups')
            ->select(['uid', 'title', 'tx_igldapssoauth_dn'], 'be_groups', [], [], ['uid' => 'ASC'])
            ->fetchAllAssociative();
    }

    /**
     * @return array<string, string> Titles of the groups indexed by DN
     */
    private function getGroups(): array
    {
        $groups = array_column($this->getGroupRecords(), 'title', 'tx_igldapssoauth_dn');
        ksort($groups);

        return $groups;
    }
}
