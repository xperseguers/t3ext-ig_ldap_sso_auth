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
use Causal\IgLdapSsoAuth\Library\Ldap;
use Causal\IgLdapSsoAuth\Tests\Functional\AbstractLdapFunctionalTestCase;
use Causal\IgLdapSsoAuth\Tests\Support\OpenLdapTestTrait;
use Causal\IgLdapSsoAuth\Utility\LdapListing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Functional test cases for the users found through aliases, against a real OpenLDAP server
 * (see Build/openldap) and the directory described in issue #231:
 *
 *     ou=WWW,ou=IT-Services,dc=example,dc=com
 *     ├─ ou=group1/ou=typo3/ou=be/cn=John Doe, ou=fe/cn=Jane Roe (aliases of cn=...,ou=people,...)
 *     └─ ou=group2/ou=typo3/ou=be/cn=John Doe, cn=Jimmy Newtron (aliases)
 *
 * Using (a part of) this tree as base DN of the users restricts them to the members of groups,
 * "cn=Max Outsider" being a user of the directory who is not member of any group.
 */
#[Group('openldap')]
class AliasUsersTest extends AbstractLdapFunctionalTestCase
{
    use OpenLdapTestTrait;

    private const WWW = 'ou=WWW,ou=IT-Services,dc=example,dc=com';

    private const GROUP2 = 'ou=group2,' . self::WWW;

    private const USERS_FILTER = '(&(objectClass=shadowAccount)(uid={USERNAME}))';

    /** Mapping of the groups as in the issue: the group is named after the "ou" of the DN of the alias */
    private const GROUPS_MAPPING = <<<'TYPOSCRIPT'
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
    public function userIsAuthenticatedThroughItsAliasWithTheDnOfTheRealUser(): void
    {
        $ldap = $this->connect(self::GROUP2);

        $dn = $ldap->validateUser('jdoe', 'jdoe-secret', self::GROUP2, self::USERS_FILTER);

        self::assertSame('cn=John Doe,ou=people,dc=example,dc=com', $dn);
    }

    #[Test]
    public function wrongPasswordIsRejected(): void
    {
        $ldap = $this->connect(self::GROUP2);

        self::assertFalse($ldap->validateUser('jdoe', 'wrong', self::GROUP2, self::USERS_FILTER));
    }

    #[Test]
    public function userNotReferencedByTheTreeCannotBeAuthenticated(): void
    {
        $ldap = $this->connect(self::GROUP2);

        // "Max Outsider" has the right password but is member of no group, "Jane Roe" is only member of group1
        self::assertFalse($ldap->validateUser('mout', 'mout-secret', self::GROUP2, self::USERS_FILTER));
        self::assertFalse($ldap->validateUser('jroe', 'jroe-secret', self::GROUP2, self::USERS_FILTER));
        self::assertNotFalse($ldap->validateUser('jroe', 'jroe-secret', self::WWW, self::USERS_FILTER));
    }

    #[Test]
    public function realUsersAreListedOnceWhateverTheNumberOfAliasesPointingToThem(): void
    {
        $ldap = $this->connect(self::WWW);
        $filter = str_replace('{USERNAME}', '*', self::USERS_FILTER);

        $page = LdapListing::fetchPage(
            $ldap,
            self::WWW,
            $filter,
            ['uid'],
            1,
            50,
            static fn(array $entry): string => strtolower($entry['dn']),
            LdapListing::MAX_SCANNED_ENTRIES,
            Ldap::DEREFERENCE_ALIASES_FOR_USERS
        );

        // John Doe is referenced by 3 aliases
        self::assertEqualsCanonicalizing(
            [
                'cn=John Doe,ou=people,dc=example,dc=com',
                'cn=Jimmy Newtron,ou=people,dc=example,dc=com',
                'cn=Jane Roe,ou=people,dc=example,dc=com',
            ],
            array_column($page->entries, 'dn')
        );
    }

    #[Test]
    public function aliasesAreNotFollowedByDefault(): void
    {
        $ldap = $this->connect(self::WWW);

        $page = LdapListing::fetchPage($ldap, self::WWW, str_replace('{USERNAME}', '*', self::USERS_FILTER), ['uid'], 1, 50);

        self::assertSame(0, $page->total);
    }

    #[Test]
    public function usersOfASubtreeAndTheirGroupsAreImported(): void
    {
        $this->insertAliasConfiguration(self::GROUP2);

        self::assertSame(Command::SUCCESS, $this->import());

        // The members of group2 (but not the other users of the directory, nor the members of group1 only)
        self::assertSame(['jdoe', 'jnewtron'], $this->getBackendUsernames());
        $john = $this->fetchRecord('be_users', 'jdoe');
        self::assertSame('John Doe', $john['realName']);
        self::assertSame('cn=John Doe,ou=people,dc=example,dc=com', $john['tx_igldapssoauth_dn']);
        // Groups are still found with the aliases and are not followed
        self::assertSame(
            ['group1', 'group2'],
            $this->getGroupTitles(GeneralUtility::intExplode(',', $john['usergroup']))
        );
    }

    #[Test]
    public function userReferencedSeveralTimesIsImportedOnce(): void
    {
        $this->insertAliasConfiguration(self::WWW);

        self::assertSame(Command::SUCCESS, $this->import());
        self::assertSame(Command::SUCCESS, $this->import());

        self::assertSame(['jdoe', 'jnewtron', 'jroe'], $this->getBackendUsernames());
    }

    private function insertAliasConfiguration(string $usersBaseDn): void
    {
        $this->insertConfiguration([
            'ldap_host' => $this->getOpenLdapHost(),
            'ldap_port' => $this->getOpenLdapPort(),
            'ldap_binddn' => 'cn=reader,dc=example,dc=com',
            'ldap_password' => 'reader',
            'be_users_basedn' => $usersBaseDn,
            'be_users_filter' => self::USERS_FILTER,
            'be_users_mapping' => "pid = 0\nrealName = <displayname>\nemail = <mail>\nusername = <uid>",
            'be_groups_basedn' => self::WWW,
            'be_groups_filter' => '(&(objectClass=alias)(aliasedObjectName={USERDN})(ou:dn:=typo3)(ou:dn:=be))',
            'be_groups_mapping' => self::GROUPS_MAPPING,
        ]);
    }

    private function import(): int
    {
        $command = new ImportUsers(GeneralUtility::makeInstance(ConfigurationRepository::class), new NullLogger());

        return (new CommandTester($command))->execute(['configuration' => 'all', '--context' => 'be']);
    }

    /**
     * @return list<string>
     */
    private function getBackendUsernames(): array
    {
        $usernames = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable('be_users')
            ->select(['username'], 'be_users')
            ->fetchFirstColumn();
        sort($usernames);

        return $usernames;
    }

    /**
     * @param list<int> $uids
     * @return list<string>
     */
    private function getGroupTitles(array $uids): array
    {
        $titles = [];
        foreach ($uids as $uid) {
            $titles[] = GeneralUtility::makeInstance(ConnectionPool::class)
                ->getConnectionForTable('be_groups')
                ->select(['title'], 'be_groups', ['uid' => $uid])
                ->fetchOne();
        }
        sort($titles);

        return $titles;
    }

    private function connect(string $usersBaseDn): Ldap
    {
        $this->initializeConfiguration($this->insertConfigurationFor($usersBaseDn), 'be');
        $ldap = GeneralUtility::makeInstance(Ldap::class);
        self::assertTrue($ldap->connect(\Causal\IgLdapSsoAuth\Library\Configuration::getLdapConfiguration()));

        return $ldap;
    }

    private function insertConfigurationFor(string $usersBaseDn): \Causal\IgLdapSsoAuth\Domain\Model\Configuration
    {
        return $this->insertConfiguration([
            'ldap_host' => $this->getOpenLdapHost(),
            'ldap_port' => $this->getOpenLdapPort(),
            'ldap_binddn' => 'cn=reader,dc=example,dc=com',
            'ldap_password' => 'reader',
            'be_users_basedn' => $usersBaseDn,
            'be_users_filter' => self::USERS_FILTER,
        ]);
    }
}
