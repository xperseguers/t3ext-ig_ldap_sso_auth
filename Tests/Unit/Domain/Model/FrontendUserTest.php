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

namespace Causal\IgLdapSsoAuth\Tests\Unit\Domain\Model;

use Causal\IgLdapSsoAuth\Domain\Model\FrontendUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * Test cases for class \Causal\IgLdapSsoAuth\Domain\Model\FrontendUser.
 */
class FrontendUserTest extends UnitTestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function stringPropertyProvider(): array
    {
        $properties = [
            'username', 'password', 'name', 'firstName', 'middleName', 'lastName',
            'address', 'telephone', 'fax', 'email', 'title', 'zip', 'city',
            'country', 'www', 'company',
        ];

        return array_combine($properties, array_map(static fn(string $p): array => [$p, ucfirst($p)], $properties));
    }

    #[Test]
    #[DataProvider('stringPropertyProvider')]
    public function settersAreFluentAndGettersReturnTheValue(string $property, string $method): void
    {
        $subject = new FrontendUser();

        $result = $subject->{'set' . $method}('some value');

        self::assertSame($subject, $result);
        self::assertSame('some value', $subject->{'get' . $method}());
    }
}
