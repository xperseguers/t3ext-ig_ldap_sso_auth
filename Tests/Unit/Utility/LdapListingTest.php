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

namespace Causal\IgLdapSsoAuth\Tests\Unit\Utility;

use Causal\IgLdapSsoAuth\Utility\LdapListing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Test cases for the helpers of \Causal\IgLdapSsoAuth\Utility\LdapListing.
 */
class LdapListingTest extends TestCase
{
    #[Test]
    public function filterIsLeftUntouchedWithoutTerm(): void
    {
        self::assertSame('(uid=*)', LdapListing::buildSearchFilter('(uid=*)', ['uid', 'cn'], ''));
        self::assertSame('(uid=*)', LdapListing::buildSearchFilter('(uid=*)', ['uid', 'cn'], '   '));
    }

    #[Test]
    public function termIsSearchedInEveryAttribute(): void
    {
        $filter = LdapListing::buildSearchFilter('(&(objectClass=person)(uid=*))', ['uid', 'givenName', 'uid'], ' john ');

        self::assertSame('(&(&(objectClass=person)(uid=*))(|(uid=*john*)(givenname=*john*)))', $filter);
    }

    #[Test]
    public function dnIsNotSearchedAsAttribute(): void
    {
        self::assertSame('(&(a=b)(|(cn=*x*)(mail=*x*)))', LdapListing::buildSearchFilter('(a=b)', ['dn', 'cn', 'mail'], 'x'));
    }

    /**
     * @param array<int, string> $attributes
     */
    #[Test]
    #[DataProvider('attributesWhichCannotBeUsed')]
    public function commonNameIsSearchedWhenThereIsNoUsableAttribute(array $attributes): void
    {
        self::assertSame('(&(a=b)(|(cn=*x*)))', LdapListing::buildSearchFilter('(a=b)', $attributes, 'x'));
    }

    /**
     * @return array<string, array{array<int, string>}>
     */
    public static function attributesWhichCannotBeUsed(): array
    {
        return [
            'none' => [[]],
            'dn only' => [['dn']],
            'unsafe name' => [['uid)(cn=*']],
            'empty name' => [['']],
        ];
    }

    #[Test]
    public function termIsEscaped(): void
    {
        $term = 'a*b(c)\\d';

        $filter = LdapListing::buildSearchFilter('(a=b)', ['cn'], $term);

        self::assertSame('(&(a=b)(|(cn=*' . ldap_escape($term, '', LDAP_ESCAPE_FILTER) . '*)))', $filter);
        self::assertStringContainsString('a\\2ab\\28c\\29\\5cd', $filter);
    }

    /**
     * @param list<int|null> $expected
     */
    #[Test]
    #[DataProvider('pageNumbers')]
    public function pageNumbersToLinkToAreComputed(int $current, int $numberOfPages, array $expected): void
    {
        self::assertSame($expected, LdapListing::getPageNumbers($current, $numberOfPages));
    }

    /**
     * @return array<string, array{int, int, list<int|null>}>
     */
    public static function pageNumbers(): array
    {
        return [
            'single page' => [1, 1, [1]],
            'few pages' => [1, 5, [1, 2, 3, 4, 5]],
            'first of many' => [1, 10, [1, 2, 3, null, 10]],
            'middle of many' => [6, 12, [1, null, 4, 5, 6, 7, 8, null, 12]],
            'gap of a single page is shown' => [5, 10, [1, 2, 3, 4, 5, 6, 7, null, 10]],
            'last of many' => [10, 10, [1, null, 8, 9, 10]],
        ];
    }
}
