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

namespace Causal\IgLdapSsoAuth\Tests\Unit\Controller;

use Causal\IgLdapSsoAuth\Controller\ModuleController;
use Causal\IgLdapSsoAuth\Domain\Model\Configuration;
use Causal\IgLdapSsoAuth\Utility\LdapPage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Extbase\Mvc\RequestInterface;
use TYPO3\CMS\Extbase\Mvc\Web\Routing\UriBuilder;

/**
 * Test cases for the listing data (pagination, search form) built by
 * \Causal\IgLdapSsoAuth\Controller\ModuleController for its views.
 */
class ModuleControllerListingTest extends TestCase
{
    #[Test]
    public function listingOfTheMiddlePageLinksToTheOtherPages(): void
    {
        $listing = $this->buildListing(new LdapPage(array_fill(0, 50, ['dn' => 'x']), 612, 6, 50), '');

        self::assertSame(6, $listing['currentPage']);
        self::assertSame(13, $listing['numberOfPages']);
        self::assertSame(251, $listing['firstItem']);
        self::assertSame(300, $listing['lastItem']);
        self::assertSame(612, $listing['total']);
        self::assertSame('/m?action=importBackendUsers&configuration=3', $listing['firstUrl']);
        self::assertSame('/m?action=importBackendUsers&configuration=3&page=5', $listing['previousUrl']);
        self::assertSame('/m?action=importBackendUsers&configuration=3&page=7', $listing['nextUrl']);
        self::assertSame('/m?action=importBackendUsers&configuration=3&page=13', $listing['lastUrl']);
        self::assertSame(
            [1, null, 4, 5, 6, 7, 8, null, 13],
            array_map(static fn(array $page): ?int => $page['number'] ?? null, $listing['pages'])
        );
        self::assertSame('/m?action=importBackendUsers&configuration=3&page=8', $listing['pages'][6]['url']);
        self::assertTrue($listing['pages'][4]['current']);
        self::assertFalse($listing['pages'][3]['current']);
    }

    #[Test]
    public function firstAndLastPagesHaveNoLinkToThemselvesAndTheirNeighbours(): void
    {
        $first = $this->buildListing(new LdapPage([['dn' => 'x']], 612, 1, 50), '');
        $last = $this->buildListing(new LdapPage([['dn' => 'x']], 612, 13, 50), '');

        self::assertSame('', $first['firstUrl']);
        self::assertSame('', $first['previousUrl']);
        self::assertNotSame('', $first['nextUrl']);
        self::assertSame('', $last['nextUrl']);
        self::assertSame('', $last['lastUrl']);
        self::assertNotSame('', $last['previousUrl']);
    }

    #[Test]
    public function searchTermIsKeptInTheLinksButNotInTheFormWhichRestartsFromTheFirstPage(): void
    {
        $listing = $this->buildListing(new LdapPage([['dn' => 'x']], 120, 2, 50), 'john doe');

        self::assertSame('john doe', $listing['search']);
        self::assertSame('/m?action=importBackendUsers&configuration=3&search=john+doe', $listing['firstUrl']);
        self::assertSame('/m?action=importBackendUsers&configuration=3&page=3&search=john+doe', $listing['nextUrl']);
        // The form has the parameters of the module, and the field of the search is in the same namespace
        self::assertSame('/m', $listing['searchFormAction']);
        self::assertSame(
            ['action' => 'importBackendUsers', 'configuration' => '3'],
            $listing['searchHiddenFields']
        );
        self::assertSame('search', $listing['searchFieldName']);
        self::assertSame('/m?action=importBackendUsers&configuration=3', $listing['resetUrl']);
    }

    #[Test]
    public function noResetLinkWithoutSearch(): void
    {
        self::assertSame('', $this->buildListing(new LdapPage([], 0, 1, 50), '')['resetUrl']);
    }

    #[Test]
    public function emptyListHasASinglePageAndNoPositions(): void
    {
        $listing = $this->buildListing(new LdapPage([], 0, 1, 50), 'nobody');

        self::assertSame(1, $listing['numberOfPages']);
        self::assertSame(0, $listing['firstItem']);
        self::assertSame(0, $listing['lastItem']);
        self::assertSame(0, $listing['total']);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildListing(LdapPage $page, string $search): array
    {
        $request = self::createStub(RequestInterface::class);
        $request->method('getControllerActionName')->willReturn('importBackendUsers');

        // A simplified URI builder: the arguments are given as such in the query string
        $uriBuilder = self::createStub(UriBuilder::class);
        $uriBuilder->method('reset')->willReturnSelf();
        $uriBuilder->method('uriFor')->willReturnCallback(
            static function (?string $action, array $arguments): string {
                // The configuration has to be given as its UID, an object would be given as "Class:uid" in the URL
                self::assertSame(3, $arguments['configuration']);

                return '/m?' . http_build_query(['action' => $action] + $arguments);
            }
        );

        $controller = (new \ReflectionClass(ModuleController::class))->newInstanceWithoutConstructor();
        foreach (['request' => $request, 'uriBuilder' => $uriBuilder] as $property => $value) {
            (new \ReflectionProperty(ModuleController::class, $property))->setValue($controller, $value);
        }
        $configuration = new Configuration();
        $configuration->setUid(3);

        $method = new \ReflectionMethod(ModuleController::class, 'buildListing');

        return $method->invoke($controller, $configuration, $page, $search);
    }
}
