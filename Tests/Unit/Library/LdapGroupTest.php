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

namespace Causal\IgLdapSsoAuth\Tests\Unit\Library;

use Causal\IgLdapSsoAuth\Library\Ldap;
use Causal\IgLdapSsoAuth\Library\LdapGroup;
use Causal\IgLdapSsoAuth\Utility\LdapUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * Test cases for class \Causal\IgLdapSsoAuth\Library\LdapGroup.
 */
class LdapGroupTest extends UnitTestCase
{
    private const FILTER = '(objectClass=groupOfNames)';

    /** @var list<array{string|null, string|null, array<int, string>}> Arguments of each LDAP search */
    private array $searches = [];

    /**
     * Creates an Ldap instance whose consecutive searches return the given results
     * (an entry list, or false when nothing is found).
     *
     * @param array<int, array<int|string, mixed>|false> $results
     */
    private function createLdap(array $results = []): Ldap
    {
        $this->searches = [];
        $current = false;

        $ldapUtility = self::createStub(LdapUtility::class);
        $ldapUtility->method('search')->willReturnCallback(
            function (?string $baseDn, ?string $filter, array $attributes) use (&$current, &$results): bool {
                $this->searches[] = [$baseDn, $filter, $attributes];
                $current = array_shift($results) ?? false;

                return $current !== false;
            }
        );
        $ldapUtility->method('getEntries')->willReturnCallback(function () use (&$current): array {
            return $current ?: [];
        });

        return new Ldap($ldapUtility);
    }

    /**
     * @return array<int|string, mixed>
     */
    private function found(string $dn): array
    {
        return ['count' => 1, 0 => ['dn' => $dn, 'count' => 1]];
    }

    #[Test]
    #[DataProvider('emptyMembershipInputProvider')]
    public function selectFromMembershipReturnsNothingWithoutUsableInput(string $filter, array $membership, bool $withLdap): void
    {
        $result = LdapGroup::selectFromMembership('dc=example,dc=com', $filter, $membership, [], true, $withLdap ? $this->createLdap() : null);

        self::assertSame(['count' => 0], $result);
    }

    /**
     * @return array<string, array{string, array<int, string>, bool}>
     */
    public static function emptyMembershipInputProvider(): array
    {
        return [
            'no membership' => [self::FILTER, [], true],
            'no filter' => ['', ['cn=a,dc=example,dc=com'], true],
            'no LDAP instance' => [self::FILTER, ['cn=a,dc=example,dc=com'], false],
        ];
    }

    #[Test]
    public function selectFromMembershipSearchesEveryGroupAndSkipsUnknownOnes(): void
    {
        $ldap = $this->createLdap([
            $this->found('cn=staff,ou=groups,dc=example,dc=com'),
            false,
            $this->found('cn=admins,ou=groups,dc=example,dc=com'),
        ]);

        $result = LdapGroup::selectFromMembership(
            'ou=groups,dc=example,dc=com',
            self::FILTER,
            [
                'count' => 3, // as returned by ldap_get_attributes(), must be ignored
                0 => 'cn=staff,ou=groups,dc=example,dc=com',
                1 => 'cn=ghosts,ou=groups,dc=example,dc=com',
                2 => 'cn=admins,ou=groups,dc=example,dc=com',
            ],
            ['cn'],
            true,
            $ldap
        );

        self::assertSame(2, $result['count']);
        self::assertSame('cn=staff,ou=groups,dc=example,dc=com', $result[0]['dn']);
        self::assertSame('cn=admins,ou=groups,dc=example,dc=com', $result[1]['dn']);
        self::assertCount(3, $this->searches);
        self::assertSame(['cn=ghosts,ou=groups,dc=example,dc=com', self::FILTER, ['cn']], $this->searches[1]);
    }

    #[Test]
    public function selectFromMembershipIgnoresGroupsOutsideOfBaseDnCaseInsensitively(): void
    {
        $ldap = $this->createLdap([$this->found('cn=staff,OU=Groups,DC=Example,DC=Com')]);

        $result = LdapGroup::selectFromMembership(
            'ou=groups,dc=example,dc=com',
            self::FILTER,
            ['cn=staff,OU=Groups,DC=Example,DC=Com', 'cn=other,ou=elsewhere,dc=example,dc=com'],
            [],
            true,
            $ldap
        );

        self::assertSame(1, $result['count']);
        self::assertCount(1, $this->searches, 'Group outside of the base DN is not searched');
    }

    #[Test]
    public function selectFromMembershipBuildsGroupsWithoutSearchingWhenNoExtendedCheckIsRequested(): void
    {
        $ldap = $this->createLdap();

        $result = LdapGroup::selectFromMembership(
            'dc=example,dc=com',
            self::FILTER,
            ['CN=Staff,OU=Groups,DC=example,DC=com'],
            [],
            false,
            $ldap
        );

        self::assertSame(1, $result['count']);
        self::assertSame('CN=Staff,OU=Groups,DC=example,DC=com', $result[0]['dn']);
        self::assertSame('Staff', $result[0]['cn'][0], 'First RDN is exposed as lowercase attribute');
        self::assertSame([], $this->searches, 'No search is performed');
    }

    #[Test]
    public function selectFromUserReturnsNothingWithoutLdapInstance(): void
    {
        self::assertSame([], LdapGroup::selectFromUser('dc=example,dc=com', '(member={USERDN})', 'uid=a', 'a'));
    }

    #[Test]
    public function selectFromUserReplacesAndEscapesPlaceholders(): void
    {
        $ldap = $this->createLdap([$this->found('cn=staff,dc=example,dc=com')]);

        $result = LdapGroup::selectFromUser(
            'ou=groups,dc=example,dc=com',
            '(|(member={USERDN})(memberUid={USERUID}))',
            'CN=Doe (Jr),DC=example,DC=com',
            'jdoe',
            ['cn'],
            $ldap
        );

        self::assertSame(1, $result['count']);
        self::assertSame(
            [['ou=groups,dc=example,dc=com', '(|(member=CN=Doe \\(Jr\\),DC=example,DC=com)(memberUid=jdoe))', ['cn']]],
            $this->searches
        );
    }

    /**
     * @param array<string, mixed> $ldapUser
     * @param array<string, mixed> $mapping
     */
    #[Test]
    #[DataProvider('membershipProvider')]
    public function getMembershipReadsTheMappedAttribute(array $ldapUser, array $mapping, mixed $expected): void
    {
        self::assertSame($expected, LdapGroup::getMembership($ldapUser, $mapping));
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, mixed>, mixed}>
     */
    public static function membershipProvider(): array
    {
        $memberOf = ['count' => 2, 0 => 'cn=a,dc=x', 1 => 'cn=b,dc=x'];

        return [
            'attribute name is matched case-insensitively' => [['memberof' => $memberOf], ['usergroup' => '<memberOf>'], $memberOf],
            'attribute missing on the user' => [['mail' => ['a@b.c']], ['usergroup' => '<memberOf>'], false],
            'no usergroup mapping' => [['memberof' => $memberOf], ['email' => '<mail>'], false],
            'mapping is not an attribute reference' => [['memberof' => $memberOf], ['usergroup' => 'static'], false],
        ];
    }

    #[Test]
    public function primaryGroupIsSearchedByGidNumber(): void
    {
        $ldap = $this->createLdap([$this->found('cn=users,ou=groups,dc=x')]);

        $groups = LdapGroup::selectPrimaryGroup('ou=groups,dc=x', ['gidnumber' => ['count' => 1, 0 => '100']], ['cn'], $ldap);

        self::assertSame(1, $groups['count']);
        self::assertSame('cn=users,ou=groups,dc=x', $groups[0]['dn']);
        self::assertSame([['ou=groups,dc=x', '(&(objectClass=posixGroup)(gidNumber=100))', ['cn']]], $this->searches);
    }

    /**
     * @param array<string, mixed> $ldapUser
     */
    #[Test]
    #[DataProvider('usersWithoutUsablePrimaryGroupProvider')]
    public function noPrimaryGroupIsSearchedWithoutValidGidNumber(array $ldapUser): void
    {
        $ldap = $this->createLdap([$this->found('cn=users,ou=groups,dc=x')]);

        $groups = LdapGroup::selectPrimaryGroup('ou=groups,dc=x', $ldapUser, [], $ldap);

        self::assertSame(['count' => 0], $groups);
        self::assertSame([], $this->searches);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function usersWithoutUsablePrimaryGroupProvider(): array
    {
        return [
            'attribute missing' => [['mail' => ['a@b.c']]],
            'empty value' => [['gidnumber' => ['count' => 1, 0 => '']]],
            'filter injection' => [['gidnumber' => ['count' => 1, 0 => '100)(objectClass=*']]],
        ];
    }

    #[Test]
    public function missingPrimaryGroupYieldsNoGroup(): void
    {
        $ldap = $this->createLdap([false]);

        self::assertSame(['count' => 0], LdapGroup::selectPrimaryGroup('ou=groups,dc=x', ['gidnumber' => [0 => '100']], [], $ldap));
    }

    /**
     * Binary SID S-1-5-21-1-2-3-<rid>
     */
    private static function sid(int $rid): string
    {
        return "\x01\x05\x00\x00\x00\x00\x00\x05" . pack('V*', 21, 1, 2, 3, $rid);
    }

    #[Test]
    public function activeDirectoryPrimaryGroupIsSearchedBySid(): void
    {
        $ldap = $this->createLdap([$this->found('cn=Domain Users,cn=Users,dc=x')]);
        $user = ['objectsid' => [0 => self::sid(1105)], 'primarygroupid' => [0 => '513']];

        $groups = LdapGroup::selectPrimaryGroup('dc=x', $user, ['cn'], $ldap);

        self::assertSame(1, $groups['count']);
        self::assertSame('cn=Domain Users,cn=Users,dc=x', $groups[0]['dn']);
        // S-1-5-21-1-2-3-513, every byte escaped
        self::assertSame(
            [['dc=x', '(&(objectClass=group)(objectSid=\\01\\05\\00\\00\\00\\00\\00\\05\\15\\00\\00\\00\\01\\00\\00\\00\\02\\00\\00\\00\\03\\00\\00\\00\\01\\02\\00\\00))', ['cn']]],
            $this->searches
        );
    }

    #[Test]
    public function activeDirectorySidTakesPrecedenceOverGidNumber(): void
    {
        $user = ['objectsid' => [0 => self::sid(1105)], 'primarygroupid' => [0 => '513'], 'gidnumber' => [0 => '100']];

        self::assertSame(self::sid(513), LdapGroup::getPrimaryGroupSid($user));
        LdapGroup::selectPrimaryGroup('dc=x', $user, [], $this->createLdap());
        self::assertStringContainsString('objectClass=group', $this->searches[0][1]);
    }

    /**
     * @param array<string, mixed> $ldapUser
     */
    #[Test]
    #[DataProvider('invalidActiveDirectoryUsersProvider')]
    public function invalidSidOrPrimaryGroupIdIsIgnored(array $ldapUser): void
    {
        self::assertNull(LdapGroup::getPrimaryGroupSid($ldapUser));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidActiveDirectoryUsersProvider(): array
    {
        return [
            'no objectSid' => [['primarygroupid' => [0 => '513']]],
            'no primaryGroupID' => [['objectsid' => [0 => self::sid(1105)]]],
            'primaryGroupID not a number' => [['objectsid' => [0 => self::sid(1105)], 'primarygroupid' => [0 => '5)(x']]],
            'primaryGroupID too large' => [['objectsid' => [0 => self::sid(1105)], 'primarygroupid' => [0 => '4294967296']]],
            'truncated SID' => [['objectsid' => [0 => substr(self::sid(1105), 0, -1)], 'primarygroupid' => [0 => '513']]],
            'not a SID' => [['objectsid' => [0 => 'S-1-5-21'], 'primarygroupid' => [0 => '513']]],
        ];
    }
}
