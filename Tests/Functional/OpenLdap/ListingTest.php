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
use Causal\IgLdapSsoAuth\Tests\Support\OpenLdapTestTrait;
use Causal\IgLdapSsoAuth\Utility\LdapListing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Functional test cases for the pagination of \Causal\IgLdapSsoAuth\Utility\LdapListing,
 * against a real OpenLDAP server (see Build/openldap) with 600 users, the server returning
 * at most 500 entries per page.
 */
#[Group('openldap')]
class ListingTest extends FunctionalTestCase
{
    use OpenLdapTestTrait;

    private const BASE_DN = 'ou=bulk,dc=example,dc=com';

    private const FILTER = '(objectClass=inetOrgPerson)';

    protected array $testExtensionsToLoad = ['causal/ig_ldap_sso_auth'];

    public static function setUpBeforeClass(): void
    {
        static::skipUnlessOpenLdapIsAvailable();
        parent::setUpBeforeClass();
    }

    #[Test]
    public function firstPageIsReturnedWithTheTotalNumberOfEntries(): void
    {
        $page = LdapListing::fetchPage($this->connect('bulkreader'), self::BASE_DN, self::FILTER, ['uid'], 1, 50);

        self::assertCount(50, $page->entries);
        self::assertSame(600, $page->total);
        self::assertSame(1, $page->page);
        self::assertSame(12, $page->getNumberOfPages());
        self::assertSame(1, $page->getFirstItem());
        self::assertSame(50, $page->getLastItem());
        self::assertFalse($page->incomplete);
    }

    #[Test]
    public function pagesDoNotOverlapAndCoverEveryEntry(): void
    {
        $ldap = $this->connect('bulkreader');

        $dns = [];
        for ($number = 1; $number <= 12; $number++) {
            $page = LdapListing::fetchPage($ldap, self::BASE_DN, self::FILTER, ['uid'], $number, 50);
            self::assertCount(50, $page->entries, 'Page ' . $number);
            self::assertSame($number, $page->page);
            $dns = array_merge($dns, array_column($page->entries, 'dn'));
        }

        self::assertCount(600, $dns);
        self::assertCount(600, array_unique($dns));
    }

    #[Test]
    public function pageBeyondTheLastOneIsReplacedByTheLastOne(): void
    {
        $ldap = $this->connect('bulkreader');
        $last = LdapListing::fetchPage($ldap, self::BASE_DN, self::FILTER, ['uid'], 12, 50);

        $beyond = LdapListing::fetchPage($ldap, self::BASE_DN, self::FILTER, ['uid'], 99, 50);

        self::assertSame(12, $beyond->page);
        self::assertSame(array_column($last->entries, 'dn'), array_column($beyond->entries, 'dn'));
    }

    #[Test]
    public function lastPageMayBeShorter(): void
    {
        $page = LdapListing::fetchPage($this->connect('bulkreader'), self::BASE_DN, self::FILTER, ['uid'], 99, 70);

        self::assertSame(9, $page->page);
        self::assertCount(600 - 8 * 70, $page->entries);
        self::assertSame(8 * 70 + 1, $page->getFirstItem());
        self::assertSame(600, $page->getLastItem());
    }

    #[Test]
    public function listIsIncompleteWhenTheServerStopsAtItsSizeLimit(): void
    {
        $page = LdapListing::fetchPage($this->connect('reader'), self::BASE_DN, self::FILTER, ['uid'], 1, 50);

        self::assertSame(500, $page->total);
        self::assertTrue($page->incomplete);
        self::assertCount(50, $page->entries);
    }

    #[Test]
    public function listIsIncompleteWhenReachingTheMaximumNumberOfEntries(): void
    {
        $page = LdapListing::fetchPage($this->connect('bulkreader'), self::BASE_DN, self::FILTER, ['uid'], 3, 50, null, 120);

        self::assertSame(120, $page->total);
        self::assertTrue($page->incomplete);
        self::assertCount(20, $page->entries);
        self::assertSame(3, $page->getNumberOfPages());
    }

    #[Test]
    public function entriesHavingTheSameIdentifierAreListedOnce(): void
    {
        // The first digit of the number of the user: 000 to 600
        $identify = static fn(array $entry): string => substr($entry['uid'][0], 4, 1);

        $page = LdapListing::fetchPage($this->connect('bulkreader'), self::BASE_DN, self::FILTER, ['uid'], 1, 50, $identify);

        self::assertSame(7, $page->total);
        self::assertCount(7, $page->entries);
        self::assertFalse($page->incomplete);
    }

    #[Test]
    public function searchRestrictsTheEntries(): void
    {
        $filter = LdapListing::buildSearchFilter(self::FILTER, ['uid', 'cn'], 'bulk04');

        $page = LdapListing::fetchPage($this->connect('bulkreader'), self::BASE_DN, $filter, ['uid', 'cn'], 1, 50);

        // bulk040 to bulk049
        self::assertSame(10, $page->total);
        self::assertSame(10, count($page->entries));
    }

    #[Test]
    public function searchIsCaseInsensitiveAndLooksInEveryAttribute(): void
    {
        $filter = LdapListing::buildSearchFilter(self::FILTER, ['uid', 'cn'], 'USER 600');

        $page = LdapListing::fetchPage($this->connect('bulkreader'), self::BASE_DN, $filter, ['uid', 'cn'], 1, 50);

        self::assertSame(['uid=bulk600,ou=bulk,dc=example,dc=com'], array_column($page->entries, 'dn'));
    }

    #[Test]
    public function specialCharactersOfTheTermAreNotInterpreted(): void
    {
        foreach (['*', ')(uid=*', '\\'] as $term) {
            $filter = LdapListing::buildSearchFilter(self::FILTER, ['uid'], $term);

            $page = LdapListing::fetchPage($this->connect('bulkreader'), self::BASE_DN, $filter, ['uid'], 1, 50);

            self::assertSame(0, $page->total, 'Term: ' . $term);
            self::assertSame([], $page->entries);
        }
    }

    #[Test]
    public function failedSearchIsAnEmptyList(): void
    {
        $page = LdapListing::fetchPage($this->connect('reader'), 'ou=unknown,dc=example,dc=com', self::FILTER, ['uid'], 1, 50);

        self::assertSame(0, $page->total);
        self::assertSame([], $page->entries);
        self::assertSame(1, $page->getNumberOfPages());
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
