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

namespace Causal\IgLdapSsoAuth\Utility;

use Causal\IgLdapSsoAuth\Library\Ldap;

/**
 * Lists LDAP entries page by page.
 *
 * The paged results of LDAP can only be followed forwards, within a connection: there is no way to
 * jump to a given page. The entries are thus streamed from the server and only the ones of the
 * requested page are kept (together with the total number of entries), which keeps the memory
 * usage low whatever the size of the directory.
 */
final class LdapListing
{
    /**
     * Maximum number of entries taken into account by a search.
     */
    public const MAX_SCANNED_ENTRIES = 50000;

    /**
     * Fetches a page of the entries found by a search.
     *
     * @param Ldap $ldap Connected instance
     * @param array<int, string> $attributes
     * @param callable(array<string, mixed>): string|null $identify Returns an identifier of the entry,
     *                                                               entries having an identifier already
     *                                                               seen are ignored (null to keep every entry)
     * @param int $dereferenceAliases One of the constants LDAP_DEREF_*
     */
    public static function fetchPage(
        Ldap $ldap,
        string $baseDn,
        string $filter,
        array $attributes,
        int $page,
        int $pageSize,
        ?callable $identify = null,
        int $maxScanned = self::MAX_SCANNED_ENTRIES,
        int $dereferenceAliases = LDAP_DEREF_NEVER
    ): LdapPage {
        $pageSize = max(1, $pageSize);
        $page = max(1, $page);
        $offset = ($page - 1) * $pageSize;

        $total = 0;
        $window = [];
        $lastEntries = [];
        $knownEntries = [];
        $incomplete = false;
        $continueLastSearch = false;

        do {
            $result = $ldap->search($baseDn, $filter, $attributes, false, 0, $continueLastSearch, $dereferenceAliases);
            unset($result['count']);
            $continueLastSearch = true;

            foreach ($result as $entry) {
                if ($identify !== null) {
                    $identifier = $identify($entry);
                    if (isset($knownEntries[$identifier])) {
                        continue;
                    }
                    $knownEntries[$identifier] = true;
                }

                if ($total >= $maxScanned) {
                    $incomplete = true;
                    break 2;
                }
                if ($total >= $offset && $total < $offset + $pageSize) {
                    $window[] = $entry;
                }
                // Kept in case the requested page is beyond the last one
                $lastEntries[] = $entry;
                if (count($lastEntries) > $pageSize) {
                    array_shift($lastEntries);
                }
                $total++;
            }

            if ($ldap->wasSizeLimitExceeded()) {
                $incomplete = true;
            }
            $hasMore = $result !== [] && $ldap->isPartialSearchResult();
        } while ($hasMore);

        $numberOfPages = max(1, (int)ceil($total / $pageSize));
        if ($page > $numberOfPages) {
            // Beyond the last page: show the last one
            $page = $numberOfPages;
            $window = array_slice($lastEntries, -($total - ($numberOfPages - 1) * $pageSize));
            if ($total === 0) {
                $window = [];
            }
        }

        return new LdapPage($window, $total, $page, $pageSize, $incomplete);
    }

    /**
     * Restricts a filter to the entries having a given term in one of the given attributes.
     *
     * @param array<int, string> $attributes The attributes in which the term is searched
     */
    public static function buildSearchFilter(string $filter, array $attributes, string $term): string
    {
        $term = trim($term);
        if ($term === '') {
            return $filter;
        }

        $searchAttributes = [];
        foreach ($attributes as $attribute) {
            $attribute = strtolower(trim($attribute));
            // "dn" is not an attribute (and other names could not be used safely in a filter)
            if ($attribute !== 'dn' && preg_match('/^[a-z][a-z0-9;.-]*$/', $attribute)) {
                $searchAttributes[$attribute] = true;
            }
        }
        if ($searchAttributes === []) {
            $searchAttributes = ['cn' => true];
        }

        $escapedTerm = ldap_escape($term, '', LDAP_ESCAPE_FILTER);
        $conditions = '';
        foreach (array_keys($searchAttributes) as $attribute) {
            $conditions .= '(' . $attribute . '=*' . $escapedTerm . '*)';
        }

        return '(&' . $filter . '(|' . $conditions . '))';
    }

    /**
     * Returns the numbers of the pages to link to, `null` standing for a gap.
     *
     * Always includes the first and last pages and the ones around the current page.
     *
     * @return list<int|null>
     */
    public static function getPageNumbers(int $currentPage, int $numberOfPages, int $around = 2): array
    {
        $pages = [];
        $previous = 0;
        for ($number = 1; $number <= $numberOfPages; $number++) {
            if ($number <= 1 || $number > $numberOfPages - 1 || abs($number - $currentPage) <= $around) {
                if ($number - $previous > 1) {
                    $pages[] = $number - $previous === 2 ? $number - 1 : null;
                }
                $pages[] = $number;
                $previous = $number;
            }
        }

        return $pages;
    }
}
