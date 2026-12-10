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

use Causal\IgLdapSsoAuth\Utility\GetFormUtility;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Test cases for \Causal\IgLdapSsoAuth\Utility\GetFormUtility.
 */
class GetFormUtilityTest extends TestCase
{
    #[Test]
    public function urlOfTheModuleIsSplitForAGetForm(): void
    {
        $url = '/typo3/module/system/txigldapssoauthM1?token=a1b2'
            . '&tx_igldapssoauth_system_igldapssoauthm1%5Baction%5D=importBackendUsers'
            . '&tx_igldapssoauth_system_igldapssoauthm1%5Bcontroller%5D=Module'
            . '&tx_igldapssoauth_system_igldapssoauthm1%5Bconfiguration%5D=3';

        $form = GetFormUtility::splitUrl($url, 'search');

        self::assertSame('/typo3/module/system/txigldapssoauthM1', $form['action']);
        self::assertSame(
            [
                'token' => 'a1b2',
                'tx_igldapssoauth_system_igldapssoauthm1[action]' => 'importBackendUsers',
                'tx_igldapssoauth_system_igldapssoauthm1[controller]' => 'Module',
                'tx_igldapssoauth_system_igldapssoauthm1[configuration]' => '3',
            ],
            $form['hiddenFields']
        );
        self::assertSame('tx_igldapssoauth_system_igldapssoauthm1[search]', $form['fieldName']);
    }

    #[Test]
    public function htmlEscapedAmpersandsAreSupported(): void
    {
        $form = GetFormUtility::splitUrl('/module?token=x&amp;ns%5Bconfiguration%5D=1', 'page');

        self::assertSame(['token' => 'x', 'ns[configuration]' => '1'], $form['hiddenFields']);
        self::assertSame('ns[page]', $form['fieldName']);
    }

    #[Test]
    public function fieldIsNotNamespacedWithoutArgumentConfiguration(): void
    {
        $form = GetFormUtility::splitUrl('/module', 'search');

        self::assertSame('/module', $form['action']);
        self::assertSame([], $form['hiddenFields']);
        self::assertSame('search', $form['fieldName']);
    }
}
