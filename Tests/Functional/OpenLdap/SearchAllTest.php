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

use Causal\IgLdapSsoAuth\Library\Ldap;
use Causal\IgLdapSsoAuth\Library\LdapGroup;
use Causal\IgLdapSsoAuth\Tests\Support\OpenLdapTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Functional test cases for the retrieval of every entry of a search with
 * \Causal\IgLdapSsoAuth\Library\Ldap::searchAll(), against a real OpenLDAP server
 * (see Build/openldap): 600 users and 600 groups, the server returning
 * at most 500 entries per page.
 */
#[Group('openldap')]
class SearchAllTest extends FunctionalTestCase
{
    use OpenLdapTestTrait;

    private const USERS = 'ou=bulk,dc=example,dc=com';

    private const FILTER = '(objectClass=inetOrgPerson)';

    protected array $testExtensionsToLoad = ['causal/ig_ldap_sso_auth'];

    public static function setUpBeforeClass(): void
    {
        static::skipUnlessOpenLdapIsAvailable();
        parent::setUpBeforeClass();
    }

    #[Test]
    public function everyEntryIsReturnedWhenTheServerReturnsEveryPage(): void
    {
        $ldap = $this->connect('bulkreader');

        $entries = $ldap->searchAll(self::USERS, self::FILTER, ['uid'], 0, $incomplete);

        self::assertSame(600, $entries['count']);
        self::assertCount(601, $entries);
        self::assertFalse($incomplete);
        self::assertCount(600, array_unique(array_column(array_filter($entries, is_array(...)), 'dn')));
    }

    #[Test]
    public function resultIsReportedIncompleteWhenTheServerStopsAtItsSizeLimit(): void
    {
        $ldap = $this->connect('reader');

        $entries = $ldap->searchAll(self::USERS, self::FILTER, ['uid'], 0, $incomplete);

        self::assertSame(500, $entries['count']);
        self::assertTrue($incomplete);
    }

    #[Test]
    public function resultIsCutAndReportedIncompleteWhenReachingTheMaximumNumberOfEntries(): void
    {
        $ldap = $this->connect('bulkreader');

        $entries = $ldap->searchAll(self::USERS, self::FILTER, ['uid'], 100, $incomplete);

        self::assertSame(100, $entries['count']);
        self::assertCount(101, $entries);
        self::assertTrue($incomplete);
    }

    #[Test]
    public function maximumNumberOfEntriesBeyondTheAvailableOnesIsNotReportedAsIncomplete(): void
    {
        $ldap = $this->connect('bulkreader');

        foreach ([600, 601, 2000] as $maxEntries) {
            $entries = $ldap->searchAll(self::USERS, self::FILTER, ['uid'], $maxEntries, $incomplete);

            self::assertSame(600, $entries['count'], 'Maximum: ' . $maxEntries);
            self::assertFalse($incomplete, 'Maximum: ' . $maxEntries);
        }
    }

    #[Test]
    public function smallResultIsReturnedAsSearchDoes(): void
    {
        $ldap = $this->connect('reader');

        $entries = $ldap->searchAll('ou=groups,dc=example,dc=com', '(objectClass=groupOfNames)', ['cn'], 2000, $incomplete);

        self::assertSame(2, $entries['count']);
        self::assertFalse($incomplete);
        self::assertEquals($ldap->search('ou=groups,dc=example,dc=com', '(objectClass=groupOfNames)', ['cn']), $entries);
    }

    #[Test]
    public function noEntryIsACountOfZeroAndAFailedSearchIsAnEmptyArray(): void
    {
        $ldap = $this->connect('reader');

        self::assertSame(['count' => 0], $ldap->searchAll('ou=groups,dc=example,dc=com', '(cn=unknown)', ['cn'], 0, $incomplete));
        self::assertFalse($incomplete);
        self::assertSame([], $ldap->searchAll('ou=unknown,dc=example,dc=com', '(cn=*)', ['cn'], 0, $incomplete));
    }

    #[Test]
    public function allTheGroupsOfAUserAreFoundBeyondTheSizeOfAPage(): void
    {
        $ldap = $this->connect('bulkreader');

        $groups = LdapGroup::selectFromUser(
            'ou=bulkgroups,dc=example,dc=com',
            '(&(objectClass=groupOfNames)(member={USERDN}))',
            'cn=Jane Roe,ou=people,dc=example,dc=com',
            '',
            ['cn'],
            $ldap
        );

        self::assertSame(600, $groups['count']);
    }

    private function connect(string $account): Ldap
    {
        $ldap = GeneralUtility::makeInstance(Ldap::class);
        self::assertTrue($ldap->connect([
            'host' => $this->getOpenLdapHost(),
            'port' => $this->getOpenLdapPort(),
            'charset' => 'utf-8',
            'server' => 0,
            'tls' => false,
            'tlsReqcert' => false,
            'ssl' => false,
            'timeout' => 0,
            'binddn' => 'cn=' . $account . ',dc=example,dc=com',
            'password' => $account,
        ]));

        return $ldap;
    }
}
