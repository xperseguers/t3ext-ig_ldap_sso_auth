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

/**
 * One page of the entries returned by an LDAP search, see {@see LdapListing::fetchPage()}.
 */
final class LdapPage
{
    /**
     * @param list<array<string, mixed>> $entries Entries of the page
     * @param int $total Number of entries found by the search
     * @param int $page Number of the page (1 for the first one)
     * @param int $pageSize Maximum number of entries of a page
     * @param bool $incomplete True if there are more entries than what was taken into account
     */
    public function __construct(
        public readonly array $entries,
        public readonly int $total,
        public readonly int $page,
        public readonly int $pageSize,
        public readonly bool $incomplete = false
    ) {}

    public function getNumberOfPages(): int
    {
        return max(1, (int)ceil($this->total / max(1, $this->pageSize)));
    }

    /**
     * Returns the position (starting at 1) of the first entry of the page, 0 if there is none.
     */
    public function getFirstItem(): int
    {
        return $this->entries === [] ? 0 : ($this->page - 1) * $this->pageSize + 1;
    }

    /**
     * Returns the position (starting at 1) of the last entry of the page, 0 if there is none.
     */
    public function getLastItem(): int
    {
        return $this->entries === [] ? 0 : $this->getFirstItem() + count($this->entries) - 1;
    }
}
