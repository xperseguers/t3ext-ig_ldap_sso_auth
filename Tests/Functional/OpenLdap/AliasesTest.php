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

use Causal\IgLdapSsoAuth\Tests\Support\OpenLdapTestTrait;
use Causal\IgLdapSsoAuth\Utility\LdapUtility;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Functional test cases for the handling of LDAP aliases by
 * \Causal\IgLdapSsoAuth\Utility\LdapUtility against a real OpenLDAP server
 * (see Build/openldap), with the directory described in issue #231:
 *
 *     ou=WWW,ou=IT-Services,dc=example,dc=com
 *     └─ ou={group1,group2}/ou=typo3/ou={be,fe}/cn=<user> (alias of cn=<user>,ou=people,...)
 *
 * A user is member of a group by means of an alias below the group.
 */
#[Group('openldap')]
class AliasesTest extends FunctionalTestCase
{
    use OpenLdapTestTrait;

    private const WWW = 'ou=WWW,ou=IT-Services,dc=example,dc=com';

    private const JOHN = 'cn=John Doe,ou=people,dc=example,dc=com';

    /** Filter of the groups of a user, as found in the issue */
    private const GROUPS_FILTER = '(&(objectClass=alias)(aliasedObjectName={USERDN})(ou:dn:=typo3)(ou:dn:=be))';

    protected array $testExtensionsToLoad = ['causal/ig_ldap_sso_auth'];

    private LdapUtility $subject;

    public static function setUpBeforeClass(): void
    {
        static::skipUnlessOpenLdapIsAvailable();
        parent::setUpBeforeClass();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->subject = new LdapUtility();
        self::assertTrue($this->subject->connect($this->getOpenLdapHost(), $this->getOpenLdapPort(), 3, 'utf-8'));
        self::assertTrue($this->subject->bind('cn=reader,dc=example,dc=com', 'reader'));
    }

    protected function tearDown(): void
    {
        if (isset($this->subject)) {
            $this->subject->disconnect();
        }
        parent::tearDown();
    }

    #[Test]
    public function aliasesAreReturnedAsEntriesWhenNotDereferencing(): void
    {
        $entries = $this->search(self::WWW, '(objectClass=alias)', ['aliasedObjectName']);

        self::assertCount(5, $entries);
        $byDn = array_column($entries, null, 'dn');
        $alias = $byDn['cn=John Doe,ou=be,ou=typo3,ou=group1,' . self::WWW];
        self::assertSame(self::JOHN, $alias['aliasedobjectname'][0]);
    }

    #[Test]
    public function userIsFoundOncePerAlias(): void
    {
        // The result is one entry per alias, not one entry per user nor per group: John is member
        // of "group1" through two aliases and of "group2" through one
        $entries = $this->search(self::WWW, str_replace('{USERDN}', self::JOHN, self::GROUPS_FILTER));

        self::assertEqualsCanonicalizing(
            [
                'cn=John Doe,ou=be,ou=typo3,ou=group1,' . self::WWW,
                'cn=John Doe,ou=lead,ou=be,ou=typo3,ou=group1,' . self::WWW,
                'cn=John Doe,ou=be,ou=typo3,ou=group2,' . self::WWW,
            ],
            array_column($entries, 'dn')
        );
    }

    #[Test]
    public function userMemberOfASingleGroupIsFoundOnce(): void
    {
        $entries = $this->search(self::WWW, str_replace('{USERDN}', 'cn=Jimmy Newtron,ou=people,dc=example,dc=com', self::GROUPS_FILTER));

        self::assertSame(['cn=Jimmy Newtron,ou=be,ou=typo3,ou=group2,' . self::WWW], array_column($entries, 'dn'));
    }

    #[Test]
    public function frontendAliasesAreExcludedByTheFilter(): void
    {
        $entries = $this->search(self::WWW, str_replace('{USERDN}', 'cn=Jane Roe,ou=people,dc=example,dc=com', self::GROUPS_FILTER));

        self::assertSame([], $entries);
    }

    #[Test]
    public function targetOfAnAliasIsNotFoundBelowTheAliasWhenNotDereferencing(): void
    {
        self::assertSame([], $this->search(self::WWW, '(uid=jdoe)', ['uid']));
    }

    #[Test]
    public function searchingBelowABaseFollowsAliasesWhenDereferencingWhileSearching(): void
    {
        $entries = $this->search(self::WWW, '(uid=jdoe)', ['uid'], LDAP_DEREF_SEARCHING);

        // The target is returned (once, although several aliases point to it) in place of the aliases,
        // and thus the information about the groups is lost
        self::assertSame([self::JOHN], array_column($entries, 'dn'));
    }

    #[Test]
    public function aliasesAreNotFollowedWhenOnlyDereferencingTheBaseObject(): void
    {
        $entries = $this->search(self::WWW, '(cn=John Doe)', ['cn'], LDAP_DEREF_FINDING);

        self::assertCount(3, $entries);
        self::assertNotContains(self::JOHN, array_column($entries, 'dn'));
    }

    /**
     * @param array<int, string> $attributes
     * @return list<array<string, mixed>>
     */
    private function search(string $baseDn, string $filter, array $attributes = ['cn'], int $dereferenceAliases = LDAP_DEREF_NEVER): array
    {
        if (!$this->subject->search($baseDn, $filter, $attributes, false, 0, 0, $dereferenceAliases)) {
            return [];
        }

        return array_values(array_filter($this->subject->getEntries(), is_int(...), ARRAY_FILTER_USE_KEY));
    }
}
