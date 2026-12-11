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

namespace Causal\IgLdapSsoAuth\Tests\Functional\Library;

use Causal\IgLdapSsoAuth\Library\Authentication;
use Causal\IgLdapSsoAuth\Tests\Functional\AbstractLdapFunctionalTestCase;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Functional test cases for the handling of groups when authenticating with
 * \Causal\IgLdapSsoAuth\Library\Authentication, against an in-memory directory.
 */
class AuthenticationLdapGroupsTest extends AbstractLdapFunctionalTestCase
{
    private const GROUP_CONFIGURATION = [
        'fe_groups_basedn' => 'ou=groups,dc=example,dc=com',
        'fe_groups_filter' => '(&(objectClass=groupOfNames)(member={USERDN}))',
        'fe_groups_mapping' => "pid = 0\ntitle = <cn>",
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory
            ->addEntry(['dn' => 'uid=newton,ou=people,dc=example,dc=com', 'cn' => 'Isaac Newton', 'sn' => 'Newton', 'mail' => 'newton@example.com', 'userPassword' => 'gravity'])
            ->addEntry(['dn' => 'uid=einstein,ou=people,dc=example,dc=com', 'cn' => 'Albert Einstein', 'sn' => 'Einstein', 'mail' => 'einstein@example.com', 'userPassword' => 'relativity'])
            ->addEntry([
                'dn' => 'cn=scientists,ou=groups,dc=example,dc=com',
                'objectClass' => 'groupOfNames',
                'member' => ['uid=newton,ou=people,dc=example,dc=com', 'uid=einstein,ou=people,dc=example,dc=com'],
            ])
            ->addEntry([
                'dn' => 'cn=staff,ou=groups,dc=example,dc=com',
                'objectClass' => 'groupOfNames',
                'member' => ['uid=einstein,ou=people,dc=example,dc=com'],
            ]);

        $this->createAuthenticationService();
    }

    #[Test]
    public function groupsOfTheUserAreCreatedAndAssigned(): void
    {
        $this->initializeConfiguration($this->insertConfiguration(self::GROUP_CONFIGURATION));

        self::assertIsArray(Authentication::ldapAuthenticate('einstein', 'relativity'), Authentication::getLastAuthenticationDiagnostic());

        $scientists = $this->fetchRecord('fe_groups', 'scientists');
        $staff = $this->fetchRecord('fe_groups', 'staff');
        self::assertIsArray($scientists);
        self::assertIsArray($staff);
        self::assertSame('cn=scientists,ou=groups,dc=example,dc=com', $scientists['tx_igldapssoauth_dn']);
        self::assertEqualsCanonicalizing(
            [(int)$scientists['uid'], (int)$staff['uid']],
            GeneralUtility::intExplode(',', $this->fetchRecord('fe_users', 'einstein')['usergroup'])
        );
    }

    #[Test]
    public function onlyGroupsOfTheUserAreAssigned(): void
    {
        $this->initializeConfiguration($this->insertConfiguration(self::GROUP_CONFIGURATION));

        self::assertIsArray(Authentication::ldapAuthenticate('newton', 'gravity'));

        $scientists = $this->fetchRecord('fe_groups', 'scientists');
        self::assertFalse($this->fetchRecord('fe_groups', 'staff'), 'Newton is not a member of "staff"');
        self::assertSame((string)$scientists['uid'], $this->fetchRecord('fe_users', 'newton')['usergroup']);
    }

    #[Test]
    public function existingLocalGroupMatchingTheLdapGroupIsReused(): void
    {
        $groupUid = $this->insertLocalGroup('Scientists (local)', 'cn=scientists,ou=groups,dc=example,dc=com');
        $this->initializeConfiguration($this->insertConfiguration(self::GROUP_CONFIGURATION));

        Authentication::ldapAuthenticate('newton', 'gravity');

        self::assertSame((string)$groupUid, $this->fetchRecord('fe_users', 'newton')['usergroup']);
    }

    #[Test]
    public function userMissingTheRequiredGroupIsRejected(): void
    {
        $staffUid = $this->insertLocalGroup('Staff', 'cn=staff,ou=groups,dc=example,dc=com');
        $this->initializeConfiguration($this->insertConfiguration(self::GROUP_CONFIGURATION + ['fe_groups_required' => (string)$staffUid]));

        self::assertFalse(Authentication::ldapAuthenticate('newton', 'gravity'));
        self::assertSame('Missing required LDAP groups.', Authentication::getLastAuthenticationDiagnostic());
        self::assertFalse($this->fetchRecord('fe_users', 'newton'));
    }

    #[Test]
    public function userHavingTheRequiredGroupIsAccepted(): void
    {
        $staffUid = $this->insertLocalGroup('Staff', 'cn=staff,ou=groups,dc=example,dc=com');
        $this->initializeConfiguration($this->insertConfiguration(self::GROUP_CONFIGURATION + ['fe_groups_required' => (string)$staffUid]));

        self::assertIsArray(Authentication::ldapAuthenticate('einstein', 'relativity'), Authentication::getLastAuthenticationDiagnostic());
    }

    #[Test]
    public function assignedGroupsAreAddedToEveryUser(): void
    {
        $visitorsUid = $this->insertLocalGroup('Visitors', '');
        $this->initializeConfiguration($this->insertConfiguration(self::GROUP_CONFIGURATION + ['fe_groups_assigned' => (string)$visitorsUid]));

        Authentication::ldapAuthenticate('newton', 'gravity');

        $groups = GeneralUtility::intExplode(',', $this->fetchRecord('fe_users', 'newton')['usergroup']);
        self::assertContains($visitorsUid, $groups);
        self::assertCount(2, $groups, 'The LDAP group and the assigned group');
    }

    #[Test]
    public function userWithoutLdapGroupsIsDeletedWhenConfigured(): void
    {
        $this->configureExtension(['TYPO3FEDeleteUserIfNoLDAPGroups' => '1']);
        $this->initializeConfiguration($this->insertConfiguration(self::GROUP_CONFIGURATION));
        $this->directory->addEntry(['dn' => 'uid=curie,ou=people,dc=example,dc=com', 'cn' => 'Marie Curie', 'sn' => 'Curie', 'mail' => 'curie@example.com', 'userPassword' => 'radium']);

        $result = Authentication::ldapAuthenticate('curie', 'radium');

        self::assertFalse($result, 'A deleted user cannot log in');
        $user = $this->fetchRecord('fe_users', 'curie');
        self::assertSame(1, (int)$user['deleted']);
        self::assertGreaterThan(0, (int)$user['endtime']);
    }

    #[Test]
    public function userWithLdapGroupsIsKeptEvenWhenDeletionIsConfigured(): void
    {
        $this->configureExtension(['TYPO3FEDeleteUserIfNoLDAPGroups' => '1']);
        $this->initializeConfiguration($this->insertConfiguration(self::GROUP_CONFIGURATION));

        self::assertIsArray(Authentication::ldapAuthenticate('einstein', 'relativity'));
        self::assertSame(0, (int)$this->fetchRecord('fe_users', 'einstein')['deleted']);
    }

    #[Test]
    public function userWithoutLdapGroupsIsKeptByDefault(): void
    {
        $this->initializeConfiguration($this->insertConfiguration(self::GROUP_CONFIGURATION));
        $this->directory->addEntry(['dn' => 'uid=curie,ou=people,dc=example,dc=com', 'cn' => 'Marie Curie', 'sn' => 'Curie', 'mail' => 'curie@example.com', 'userPassword' => 'radium']);

        self::assertIsArray(Authentication::ldapAuthenticate('curie', 'radium'));
        self::assertSame(0, (int)$this->fetchRecord('fe_users', 'curie')['deleted']);
    }

    #[Test]
    public function existingUserLosingAllLdapGroupsIsDeletedOnNextLogin(): void
    {
        $this->configureExtension(['TYPO3FEDeleteUserIfNoLDAPGroups' => '1']);
        $this->initializeConfiguration($this->insertConfiguration(self::GROUP_CONFIGURATION));
        self::assertIsArray(Authentication::ldapAuthenticate('einstein', 'relativity'));

        // Einstein leaves every group
        $this->directory
            ->addEntry(['dn' => 'cn=scientists,ou=groups,dc=example,dc=com', 'objectClass' => 'groupOfNames', 'member' => ['uid=newton,ou=people,dc=example,dc=com']])
            ->addEntry(['dn' => 'cn=staff,ou=groups,dc=example,dc=com', 'objectClass' => 'groupOfNames', 'member' => ['uid=newton,ou=people,dc=example,dc=com']]);

        self::assertFalse(Authentication::ldapAuthenticate('einstein', 'relativity'));
        self::assertSame(1, (int)$this->fetchRecord('fe_users', 'einstein')['deleted']);
    }

    #[Test]
    public function userIsKeptWhenTheGroupSearchFails(): void
    {
        $this->configureExtension(['TYPO3FEDeleteUserIfNoLDAPGroups' => '1']);
        // The base DN of the groups does not exist: the search fails, which is not "no groups"
        $this->initializeConfiguration($this->insertConfiguration(['fe_groups_basedn' => 'ou=missing,dc=other,dc=org'] + self::GROUP_CONFIGURATION));

        self::assertIsArray(Authentication::ldapAuthenticate('newton', 'gravity'));
        self::assertSame(0, (int)$this->fetchRecord('fe_users', 'newton')['deleted']);
    }

    #[Test]
    public function primaryGroupIsAssignedWhenRequested(): void
    {
        $this->addPosixUsers();
        $this->initializeConfiguration($this->insertConfiguration(self::GROUP_CONFIGURATION + ['include_primary_group' => 1]));

        self::assertIsArray(Authentication::ldapAuthenticate('einstein', 'relativity'), Authentication::getLastAuthenticationDiagnostic());

        $users = $this->fetchRecord('fe_groups', 'users');
        $scientists = $this->fetchRecord('fe_groups', 'scientists');
        $staff = $this->fetchRecord('fe_groups', 'staff');
        self::assertIsArray($users, 'The primary group (gidNumber 100) is imported');
        self::assertEqualsCanonicalizing(
            [(int)$users['uid'], (int)$scientists['uid'], (int)$staff['uid']],
            GeneralUtility::intExplode(',', $this->fetchRecord('fe_users', 'einstein')['usergroup'])
        );
    }

    #[Test]
    public function primaryGroupIsIgnoredByDefault(): void
    {
        $this->addPosixUsers();
        $this->initializeConfiguration($this->insertConfiguration(self::GROUP_CONFIGURATION));

        self::assertIsArray(Authentication::ldapAuthenticate('einstein', 'relativity'));

        self::assertFalse($this->fetchRecord('fe_groups', 'users'));
    }

    #[Test]
    public function primaryGroupIsNotDuplicatedWhenAlsoAMember(): void
    {
        $this->addPosixUsers();
        $this->directory->addEntry([
            'dn' => 'cn=users,ou=groups,dc=example,dc=com',
            'objectClass' => ['posixGroup', 'groupOfNames'],
            'gidNumber' => '100',
            'member' => ['uid=einstein,ou=people,dc=example,dc=com'],
        ]);
        $this->initializeConfiguration($this->insertConfiguration(self::GROUP_CONFIGURATION + ['include_primary_group' => 1]));

        self::assertIsArray(Authentication::ldapAuthenticate('einstein', 'relativity'));

        self::assertCount(3, GeneralUtility::intExplode(',', $this->fetchRecord('fe_users', 'einstein')['usergroup']), 'scientists, staff and users (once)');
    }

    #[Test]
    public function userWithoutGidNumberStillGetsHisOtherGroups(): void
    {
        $this->addPosixUsers();
        $this->initializeConfiguration($this->insertConfiguration(self::GROUP_CONFIGURATION + ['include_primary_group' => 1]));

        self::assertIsArray(Authentication::ldapAuthenticate('newton', 'gravity'));

        self::assertFalse($this->fetchRecord('fe_groups', 'users'));
        self::assertSame((string)$this->fetchRecord('fe_groups', 'scientists')['uid'], $this->fetchRecord('fe_users', 'newton')['usergroup']);
    }

    #[Test]
    public function primaryGroupIsAssignedWhenGroupsAreEvaluatedFromTheUser(): void
    {
        $this->addPosixUsers();
        $this->directory->addEntry([
            'dn' => 'uid=einstein,ou=people,dc=example,dc=com', 'cn' => 'Albert Einstein', 'sn' => 'Einstein', 'mail' => 'einstein@example.com',
            'userPassword' => 'relativity', 'gidNumber' => '100',
            'memberOf' => ['cn=staff,ou=groups,dc=example,dc=com'],
        ]);
        $this->initializeConfiguration($this->insertConfiguration([
            'group_membership' => 2,
            'include_primary_group' => 1,
            'fe_users_mapping' => "pid = 0\nusername = <uid>\nusergroup = <memberOf>",
            'fe_groups_filter' => '(objectClass=groupOfNames)',
        ] + self::GROUP_CONFIGURATION));

        self::assertIsArray(Authentication::ldapAuthenticate('einstein', 'relativity'), Authentication::getLastAuthenticationDiagnostic());

        self::assertIsArray($this->fetchRecord('fe_groups', 'users'));
        self::assertIsArray($this->fetchRecord('fe_groups', 'staff'));
    }

    #[Test]
    public function activeDirectoryPrimaryGroupIsAssignedWhenRequested(): void
    {
        $sid = static fn(int $rid): string => "\x01\x05\x00\x00\x00\x00\x00\x05" . pack('V*', 21, 1, 2, 3, $rid);
        $this->directory
            ->addEntry(['dn' => 'uid=einstein,ou=people,dc=example,dc=com', 'cn' => 'Albert Einstein', 'sn' => 'Einstein', 'mail' => 'einstein@example.com', 'userPassword' => 'relativity', 'objectSid' => $sid(1105), 'primaryGroupID' => '513'])
            ->addEntry(['dn' => 'cn=Domain Users,ou=groups,dc=example,dc=com', 'objectClass' => 'group', 'objectSid' => $sid(513)])
            ->addEntry(['dn' => 'cn=Domain Admins,ou=groups,dc=example,dc=com', 'objectClass' => 'group', 'objectSid' => $sid(512)]);
        $this->initializeConfiguration($this->insertConfiguration(self::GROUP_CONFIGURATION + ['include_primary_group' => 1]));

        self::assertIsArray(Authentication::ldapAuthenticate('einstein', 'relativity'), Authentication::getLastAuthenticationDiagnostic());

        self::assertIsArray($this->fetchRecord('fe_groups', 'Domain Users'));
        self::assertFalse($this->fetchRecord('fe_groups', 'Domain Admins'), 'Only the group matching the primaryGroupID');
    }

    private function addPosixUsers(): void
    {
        $this->directory
            ->addEntry(['dn' => 'uid=einstein,ou=people,dc=example,dc=com', 'cn' => 'Albert Einstein', 'sn' => 'Einstein', 'mail' => 'einstein@example.com', 'userPassword' => 'relativity', 'gidNumber' => '100'])
            ->addEntry(['dn' => 'cn=users,ou=groups,dc=example,dc=com', 'objectClass' => 'posixGroup', 'gidNumber' => '100']);
    }

    private function insertLocalGroup(string $title, string $dn): int
    {
        $connection = GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('fe_groups');
        $connection->insert('fe_groups', ['pid' => 0, 'title' => $title, 'tx_igldapssoauth_dn' => $dn]);

        return (int)$connection->lastInsertId();
    }
}
