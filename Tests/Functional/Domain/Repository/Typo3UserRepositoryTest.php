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

namespace Causal\IgLdapSsoAuth\Tests\Functional\Domain\Repository;

use Causal\IgLdapSsoAuth\Domain\Repository\Typo3UserRepository;
use Causal\IgLdapSsoAuth\Library\Configuration;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Functional test cases for class \Causal\IgLdapSsoAuth\Domain\Repository\Typo3UserRepository.
 */
class Typo3UserRepositoryTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [
        'causal/ig_ldap_sso_auth',
    ];

    /** @var array<string, mixed> */
    private array $originalConfiguration = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Configuration keeps its state in static properties: save it and start clean
        foreach (['mode', 'be'] as $property) {
            $this->originalConfiguration[$property] = $this->configurationProperty($property)->getValue();
        }
        $this->configurationProperty('mode')->setValue(null, 'be');
        $this->configurationProperty('be')->setValue(null, [
            'keepTYPO3Groups' => true,
            'assignGroups' => [],
            'updateAdminAttribForGroups' => [],
        ]);

        // Local groups 7, 3, 5 and 2, and an LDAP group 9
        $connection = GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('be_groups');
        foreach ([2 => '', 3 => '', 5 => '', 7 => '', 9 => 'cn=ldap,dc=example,dc=com'] as $uid => $dn) {
            $connection->insert('be_groups', [
                'uid' => $uid,
                'pid' => 0,
                'title' => 'Group ' . $uid,
                'tx_igldapssoauth_dn' => $dn,
            ]);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->originalConfiguration as $property => $value) {
            $this->configurationProperty($property)->setValue(null, $value);
        }
        parent::tearDown();
    }

    #[Test]
    public function localGroupsRetainTheirOrder(): void
    {
        $user = Typo3UserRepository::setUserGroups(['usergroup' => '7,3,5,2'], [], 'be_groups');

        self::assertSame('7,3,5,2', $user['usergroup']);
    }

    #[Test]
    public function invalidAndLdapGroupsAreDropped(): void
    {
        // 9 is bound to LDAP and 42 does not exist
        $user = Typo3UserRepository::setUserGroups(['usergroup' => '5,9,42,2,7'], [], 'be_groups');

        self::assertSame('5,2,7', $user['usergroup']);
    }

    #[Test]
    public function ldapGroupsComeFirstFollowedByLocalGroupsInTheirOrder(): void
    {
        $user = Typo3UserRepository::setUserGroups(
            ['usergroup' => '7,3,5'],
            [['uid' => 9], ['uid' => 3]],
            'be_groups'
        );

        self::assertSame('9,3,7,5', $user['usergroup']);
    }

    #[Test]
    public function localGroupsAreDroppedUnlessKept(): void
    {
        $this->configurationProperty('be')->setValue(null, [
            'keepTYPO3Groups' => false,
            'assignGroups' => [],
            'updateAdminAttribForGroups' => [],
        ]);

        $user = Typo3UserRepository::setUserGroups(['usergroup' => '7,3,5'], [['uid' => 9]], 'be_groups');

        self::assertSame('9', $user['usergroup']);
    }

    private function configurationProperty(string $name): \ReflectionProperty
    {
        return new \ReflectionProperty(Configuration::class, $name);
    }
}
