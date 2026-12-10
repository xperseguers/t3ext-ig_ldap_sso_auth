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
 * Functional test cases for \Causal\IgLdapSsoAuth\Utility\LdapUtility against a real
 * OpenLDAP server (see Build/openldap), the layer talking to the PHP "ldap" extension.
 */
#[Group('openldap')]
class LdapUtilityTest extends FunctionalTestCase
{
    use OpenLdapTestTrait;

    protected array $testExtensionsToLoad = ['causal/ig_ldap_sso_auth'];

    private LdapUtility $subject;

    public static function setUpBeforeClass(): void
    {
        // Skipping the whole class also spares the (slow) setup of the test instance
        static::skipUnlessOpenLdapIsAvailable();
        parent::setUpBeforeClass();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->subject = new LdapUtility();
        self::assertTrue($this->subject->connect($this->getOpenLdapHost(), $this->getOpenLdapPort(), 3, 'utf-8'));
    }

    protected function tearDown(): void
    {
        if (isset($this->subject)) {
            $this->subject->disconnect();
        }
        parent::tearDown();
    }

    #[Test]
    public function bindingWithValidCredentialsSucceeds(): void
    {
        self::assertTrue($this->subject->bind('cn=reader,dc=example,dc=com', 'reader'));
    }

    #[Test]
    public function bindingWithWrongPasswordFails(): void
    {
        self::assertFalse($this->subject->bind('cn=reader,dc=example,dc=com', 'wrong'));
        self::assertNotEmpty($this->subject->getStatus()['bind']['status'] ?? '');
    }

    #[Test]
    public function userCanBindWithItsOwnDn(): void
    {
        self::assertTrue($this->subject->bind('uid=newton,ou=people,dc=example,dc=com', 'gravity'));
        self::assertFalse($this->subject->bind('uid=newton,ou=people,dc=example,dc=com', 'relativity'));
    }

    #[Test]
    public function searchReturnsEntriesBelowTheBaseDn(): void
    {
        $this->bindAsReader();

        self::assertTrue($this->subject->search('ou=people,dc=example,dc=com', '(uid=*)', ['uid', 'mail']));

        // Other entries may be added to the directory for other tests, see Build/openldap
        $byDn = array_column($this->getEntries(), null, 'dn');
        self::assertArrayHasKey('uid=newton,ou=people,dc=example,dc=com', $byDn);
        self::assertArrayHasKey('uid=tesla,ou=people,dc=example,dc=com', $byDn);
        self::assertArrayNotHasKey('uid=bulk001,ou=bulk,dc=example,dc=com', $byDn);
        self::assertSame('einstein@example.com', $byDn['uid=einstein,ou=people,dc=example,dc=com']['mail'][0]);
    }

    #[Test]
    public function searchFilterIsEvaluatedByTheServer(): void
    {
        $this->bindAsReader();

        self::assertTrue($this->subject->search('ou=people,dc=example,dc=com', '(&(objectClass=inetOrgPerson)(!(uid=tesla))(|(uid=newton)(mail=ein*)))', ['uid']));

        self::assertEqualsCanonicalizing(
            ['uid=newton,ou=people,dc=example,dc=com', 'uid=einstein,ou=people,dc=example,dc=com'],
            array_column($this->getEntries(), 'dn')
        );
    }

    #[Test]
    public function groupsOfAUserAreFoundFromItsDn(): void
    {
        $this->bindAsReader();

        self::assertTrue($this->subject->search(
            'ou=groups,dc=example,dc=com',
            '(&(objectClass=groupOfNames)(member=uid=einstein,ou=people,dc=example,dc=com))',
            ['cn']
        ));

        self::assertEqualsCanonicalizing(['scientists', 'staff'], array_column(array_column($this->getEntries(), 'cn'), 0));
    }

    #[Test]
    public function extensibleMatchOnTheDnIsSupported(): void
    {
        $this->bindAsReader();

        self::assertTrue($this->subject->search('dc=example,dc=com', '(&(objectClass=groupOfNames)(ou:dn:=groups))', ['cn']));

        self::assertSame(2, $this->subject->getEntries()['count']);
    }

    #[Test]
    public function searchBelowAnUnknownBaseDnFails(): void
    {
        $this->bindAsReader();

        self::assertFalse($this->subject->search('ou=unknown,dc=example,dc=com', '(uid=*)', ['uid']));
    }

    #[Test]
    public function allEntriesAreFetchedWithPaginationWhenTheServerAllowsIt(): void
    {
        $this->bindAsReader('bulkreader');

        [$total, $pages] = $this->fetchAllPages('ou=bulk,dc=example,dc=com', '(objectClass=inetOrgPerson)');

        self::assertSame(600, $total);
        self::assertSame(2, $pages);
    }

    #[Test]
    public function regularAccountIsLimitedByTheSizeLimitOfTheServerEvenWithPagination(): void
    {
        // The server counts the entries of all the pages together: only 500 of the 600 entries
        // may be retrieved, whatever the number of pages (OpenLDAP default for non-admin accounts)
        $this->bindAsReader();

        [$total, $pages] = $this->fetchAllPages('ou=bulk,dc=example,dc=com', '(objectClass=inetOrgPerson)');

        self::assertSame(500, $total);
        self::assertSame(1, $pages);
    }

    #[Test]
    public function paginationEndsWhenTheServerStopsBecauseOfItsSizeLimit(): void
    {
        $this->bindAsReader();
        self::assertTrue($this->subject->search('ou=bulk,dc=example,dc=com', '(objectClass=inetOrgPerson)', ['uid']));
        self::assertSame(500, $this->subject->getEntries()['count']);
        self::assertTrue($this->subject->hasMoreEntries());
        self::assertFalse($this->subject->wasSizeLimitExceeded());

        self::assertTrue($this->subject->search('ou=bulk,dc=example,dc=com', '(objectClass=inetOrgPerson)', ['uid'], false, 0, 0, LDAP_DEREF_NEVER, true));
        self::assertSame(0, $this->subject->getEntries()['count'] ?? 0);

        // The last page is empty: there is no next page and the result is known to be incomplete
        self::assertFalse($this->subject->hasMoreEntries());
        self::assertTrue($this->subject->wasSizeLimitExceeded());
    }

    #[Test]
    public function sizeLimitIsNotReportedWhenEveryEntryWasReturned(): void
    {
        $this->bindAsReader('bulkreader');

        $this->fetchAllPages('ou=bulk,dc=example,dc=com', '(objectClass=inetOrgPerson)');

        self::assertFalse($this->subject->wasSizeLimitExceeded());
    }

    private function bindAsReader(string $name = 'reader'): void
    {
        self::assertTrue($this->subject->bind('cn=' . $name . ',dc=example,dc=com', $name));
    }

    /**
     * Returns the entries of the last search (without the "count" element).
     *
     * @return list<array<string, mixed>>
     */
    private function getEntries(): array
    {
        $entries = $this->subject->getEntries();

        return array_values(array_filter($entries, is_int(...), ARRAY_FILTER_USE_KEY));
    }

    /**
     * Fetches all the pages of a search, as far as the server provides them.
     *
     * @return array{int, int} Number of entries and of pages (not counting the last, empty, page)
     */
    private function fetchAllPages(string $baseDn, string $filter): array
    {
        $total = 0;
        $pages = 0;
        $continue = false;
        do {
            self::assertTrue($this->subject->search($baseDn, $filter, ['uid'], false, 0, 0, LDAP_DEREF_NEVER, $continue));
            $count = $this->subject->getEntries()['count'];
            $total += $count;
            $pages += $count > 0 ? 1 : 0;
            $continue = true;
        } while ($count > 0 && $this->subject->hasMoreEntries());

        return [$total, $pages];
    }
}
