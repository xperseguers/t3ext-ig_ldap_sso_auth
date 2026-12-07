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

use Causal\IgLdapSsoAuth\Library\Authentication;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * Unit test cases for class \Causal\IgLdapSsoAuth\Library\Authentication.
 */
class AuthenticationTest extends \TYPO3\TestingFramework\Core\Unit\UnitTestCase
{
    #[Test]
    #[DataProvider('dnProvider')]
    public function canExtractRelativeDistinguishedNames($dn, $limit, $expected)
    {
        $parts = Authentication::getRelativeDistinguishedNames($dn, $limit);
        self::assertSame($expected, $parts);
    }

    public static function dnProvider(): array
    {
        return [
            ['uid=newton,ou=department,dc=example,dc=com', null, ['uid=newton', 'ou=department', 'dc=example', 'dc=com']],
            ['uid=newton,ou=department,dc=example,dc=com', 2, ['uid=newton', 'ou=department,dc=example,dc=com']],
            ['uid=newton,ou=department,dc=example,dc=com', 3, ['uid=newton', 'ou=department', 'dc=example,dc=com']],
            ['CN=Doering\\, Olaf,OU=Admins,OU=IT,DC=my-company,DN=local', null, ['CN=Doering\\, Olaf', 'OU=Admins', 'OU=IT', 'DC=my-company' , 'DN=local']],
            ['CN=Doering\\, Olaf,OU=Admins,OU=IT,DC=my-company,DN=local', 2, ['CN=Doering\\, Olaf', 'OU=Admins,OU=IT,DC=my-company,DN=local']],
        ];
    }
}
