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

namespace Causal\IgLdapSsoAuth\Tests\Unit\Library;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Causal\IgLdapSsoAuth\Library\Configuration;

/**
 * Test cases for class \Causal\IgLdapSsoAuth\Library\Configuration.
 */
class ConfigurationTest extends \TYPO3\TestingFramework\Core\Unit\UnitTestCase
{
    #[Test]
    #[DataProvider('usernameFilterProvider')]
    public function canGetUsernameAttribute($filter, $expected)
    {
        $attribute = Configuration::getUsernameAttribute($filter);
        self::assertSame($expected, $attribute);
    }

    public static function usernameFilterProvider(): array
    {
        return [
            ['', ''],
            [null, ''],
            ['uid={USERNAME}', 'uid'],
            ['(uid={USERNAME})', 'uid'],
            ['(&(uid={USERNAME})(objectClass=posixAccount)', 'uid'],
            ['(&(objectClass=organizationalPerson)(mail=*@domain*)(sAMAccountName={USERNAME}))', 'sAMAccountName'],
        ];
    }
}
