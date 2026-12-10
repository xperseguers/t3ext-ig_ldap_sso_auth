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

namespace Causal\IgLdapSsoAuth\Tests\Functional\Module;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\View\ViewFactoryData;
use TYPO3\CMS\Core\View\ViewFactoryInterface;
use TYPO3\CMS\Fluid\View\StandaloneView;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Functional test cases for the partials showing the search form and the pagination in the
 * backend module.
 */
class ListingPartialsTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = ['causal/ig_ldap_sso_auth'];

    #[Test]
    public function paginationShowsTheSummaryAndTheLinks(): void
    {
        $html = $this->render('ListingPagination', ['listing' => $this->createListing(currentPage: 6)]);

        self::assertStringContainsString('251 to 300 of 612', $html);
        // Current page is not a link
        self::assertMatchesRegularExpression('#<li class="page-item active"[^>]*><span class="page-link">6</span></li>#', $html);
        self::assertStringContainsString('<a class="page-link" href="/page/7">7</a>', $html);
        self::assertStringContainsString('<a class="page-link" href="/page/1">1</a>', $html);
        self::assertStringContainsString('<a class="page-link" href="/page/13">13</a>', $html);
        // Gaps
        self::assertSame(2, substr_count($html, '&hellip;'));
        self::assertStringContainsString('href="/page/5"', $html);
        self::assertStringContainsString('href="/page/8"', $html);
        self::assertStringNotContainsString('page-item disabled"><span class="page-link">&laquo;', $html);
    }

    #[Test]
    public function previousAndFirstLinksAreDisabledOnTheFirstPage(): void
    {
        $html = $this->render('ListingPagination', ['listing' => $this->createListing(currentPage: 1)]);

        self::assertStringContainsString('<li class="page-item disabled"><span class="page-link">&laquo;</span></li>', $html);
        self::assertStringContainsString('<li class="page-item disabled"><span class="page-link">&lsaquo;</span></li>', $html);
        self::assertStringContainsString('href="/page/2"', $html);
        self::assertStringContainsString('title="Next page"', $html);
    }

    #[Test]
    public function nextAndLastLinksAreDisabledOnTheLastPage(): void
    {
        $html = $this->render('ListingPagination', ['listing' => $this->createListing(currentPage: 13)]);

        self::assertStringContainsString('<li class="page-item disabled"><span class="page-link">&rsaquo;</span></li>', $html);
        self::assertStringContainsString('<li class="page-item disabled"><span class="page-link">&raquo;</span></li>', $html);
        self::assertStringContainsString('title="Previous page"', $html);
    }

    #[Test]
    public function singlePageHasASummaryOnly(): void
    {
        $listing = $this->createListing(currentPage: 1, total: 12, numberOfPages: 1);

        $html = $this->render('ListingPagination', ['listing' => $listing]);

        self::assertStringContainsString('1 to 12 of 12', $html);
        self::assertStringNotContainsString('pagination', str_replace('tx-igldapssoauth-pagination', '', $html));
    }

    #[Test]
    public function nothingIsShownForAnEmptyList(): void
    {
        $html = $this->render('ListingPagination', ['listing' => $this->createListing(currentPage: 1, total: 0, numberOfPages: 1)]);

        self::assertSame('', trim(strip_tags($html)));
    }

    #[Test]
    public function searchFormKeepsTheParametersOfTheModuleAsHiddenFields(): void
    {
        $listing = $this->createListing(currentPage: 1);
        $listing['search'] = 'o"brien <b>';
        $listing['resetUrl'] = '/module?token=abc';

        $html = $this->render('ListingSearch', ['listing' => $listing]);

        self::assertStringContainsString('method="get" action="/typo3/module/system/txigldapssoauthM1"', $html);
        self::assertStringContainsString('<input type="hidden" name="token" value="abc"/>', $html);
        self::assertStringContainsString('<input type="hidden" name="ns[configuration]" value="3"/>', $html);
        self::assertStringContainsString('name="ns[search]"', $html);
        // The term is escaped
        self::assertStringContainsString('value="o&quot;brien &lt;b&gt;"', $html);
        self::assertStringNotContainsString('<b>', $html);
        self::assertStringContainsString('href="/module?token=abc"', $html);
    }

    #[Test]
    public function searchFormHasNoLinkToClearTheSearchWhenThereIsNoSearch(): void
    {
        $html = $this->render('ListingSearch', ['listing' => $this->createListing(currentPage: 1)]);

        self::assertStringContainsString('Search', $html);
        self::assertStringNotContainsString('Clear search', $html);
    }

    /**
     * @return array<string, mixed>
     */
    private function createListing(int $currentPage, int $total = 612, int $numberOfPages = 13): array
    {
        $pages = [];
        foreach (\Causal\IgLdapSsoAuth\Utility\LdapListing::getPageNumbers($currentPage, $numberOfPages) as $number) {
            $pages[] = $number === null
                ? ['ellipsis' => true]
                : ['number' => $number, 'url' => '/page/' . $number, 'current' => $number === $currentPage];
        }

        return [
            'search' => '',
            'total' => $total,
            'firstItem' => $total === 0 ? 0 : ($currentPage - 1) * 50 + 1,
            'lastItem' => $total === 0 ? 0 : min($total, $currentPage * 50),
            'currentPage' => $currentPage,
            'numberOfPages' => $numberOfPages,
            'pages' => $pages,
            'firstUrl' => $currentPage > 1 ? '/page/1' : '',
            'previousUrl' => $currentPage > 1 ? '/page/' . ($currentPage - 1) : '',
            'nextUrl' => $currentPage < $numberOfPages ? '/page/' . ($currentPage + 1) : '',
            'lastUrl' => $currentPage < $numberOfPages ? '/page/' . $numberOfPages : '',
            'searchFormAction' => '/typo3/module/system/txigldapssoauthM1',
            'searchHiddenFields' => ['token' => 'abc', 'ns[configuration]' => '3'],
            'searchFieldName' => 'ns[search]',
            'resetUrl' => '',
        ];
    }

    /**
     * @param array<string, mixed> $variables
     */
    private function render(string $partial, array $variables): string
    {
        // As in the backend module (a frontend request would need a site to translate labels)
        $request = (new ServerRequest('https://example.com/typo3/', 'GET'))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE);
        $originalRequest = $GLOBALS['TYPO3_REQUEST'] ?? null;
        $GLOBALS['TYPO3_REQUEST'] = $request;

        try {
            return $this->renderPartial($partial, $variables, $request);
        } finally {
            $GLOBALS['TYPO3_REQUEST'] = $originalRequest;
        }
    }

    /**
     * @param array<string, mixed> $variables
     */
    private function renderPartial(string $partial, array $variables, ServerRequest $request): string
    {
        $file = ExtensionManagementUtility::extPath('ig_ldap_sso_auth') . 'Resources/Private/Partials/' . $partial . '.html';

        if (interface_exists(ViewFactoryInterface::class)) {
            $view = $this->get(ViewFactoryInterface::class)->create(new ViewFactoryData(templatePathAndFilename: $file, request: $request));
            $view->assignMultiple($variables);

            return $view->render();
        }

        /** @var StandaloneView $view */
        $view = GeneralUtility::makeInstance(StandaloneView::class);
        $view->setTemplatePathAndFilename($file);
        $view->assignMultiple($variables);

        return $view->render();
    }
}
