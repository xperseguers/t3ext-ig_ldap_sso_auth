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

use Causal\IgLdapSsoAuth\Utility\LdapPage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Test cases for \Causal\IgLdapSsoAuth\Utility\LdapPage.
 */
class LdapPageTest extends TestCase
{
    #[Test]
    public function positionsOfTheEntriesOfAPageAreComputed(): void
    {
        $page = new LdapPage([['dn' => 'a'], ['dn' => 'b'], ['dn' => 'c']], 123, 3, 50);

        self::assertSame(101, $page->getFirstItem());
        self::assertSame(103, $page->getLastItem());
        self::assertSame(3, $page->getNumberOfPages());
    }

    #[Test]
    public function emptyListHasOnePageAndNoPositions(): void
    {
        $page = new LdapPage([], 0, 1, 50);

        self::assertSame(0, $page->getFirstItem());
        self::assertSame(0, $page->getLastItem());
        self::assertSame(1, $page->getNumberOfPages());
    }

    #[Test]
    public function exactMultipleOfThePageSizeDoesNotAddAPage(): void
    {
        self::assertSame(2, (new LdapPage([], 100, 1, 50))->getNumberOfPages());
        self::assertSame(3, (new LdapPage([], 101, 1, 50))->getNumberOfPages());
    }
}
