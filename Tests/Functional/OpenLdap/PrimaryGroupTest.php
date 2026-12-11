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

namespace Causal\IgLdapSsoAuth\Tests\Functional\OpenLdap;

use Causal\IgLdapSsoAuth\Library\Ldap;
use Causal\IgLdapSsoAuth\Library\LdapGroup;
use Causal\IgLdapSsoAuth\Tests\Support\OpenLdapTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Functional test cases for the retrieval of the primary group of a user (RFC 2307 "gidNumber")
 * with \Causal\IgLdapSsoAuth\Library\LdapGroup, against a real OpenLDAP server (see Build/openldap).
 */
#[Group('openldap')]
class PrimaryGroupTest extends FunctionalTestCase
{
    use OpenLdapTestTrait;

    private const GROUPS = 'ou=posix,dc=example,dc=com';

    protected array $testExtensionsToLoad = ['causal/ig_ldap_sso_auth'];

    public static function setUpBeforeClass(): void
    {
        static::skipUnlessOpenLdapIsAvailable();
        parent::setUpBeforeClass();
    }

    #[Test]
    public function primaryGroupNotListingItsMemberIsFound(): void
    {
        $ldap = $this->connect();
        $user = $ldap->search(self::GROUPS, '(uid=curie)', ['uid', 'gidnumber']);
        self::assertSame('1000', $user[0]['gidnumber'][0] ?? null);

        $groups = LdapGroup::selectPrimaryGroup(self::GROUPS, $user[0], ['cn'], $ldap);

        self::assertSame(1, $groups['count']);
        self::assertSame('cn=physicists,ou=posix,dc=example,dc=com', $groups[0]['dn']);
    }

    #[Test]
    public function otherGroupsAreNotMistakenForThePrimaryGroup(): void
    {
        $ldap = $this->connect();

        $groups = LdapGroup::selectPrimaryGroup(self::GROUPS, ['gidnumber' => ['count' => 1, 0 => '999']], ['cn'], $ldap);

        self::assertSame(['count' => 0], $groups);
    }

    private function connect(): Ldap
    {
        $ldap = GeneralUtility::makeInstance(Ldap::class);
        self::assertTrue($ldap->connect([
            'host' => $this->getOpenLdapHost(),
            'port' => $this->getOpenLdapPort(),
            'charset' => 'utf-8',
            'server' => 0,
            'tls' => false,
            'tlsReqcert' => false,
            'ssl' => false,
            'timeout' => 0,
            'binddn' => 'cn=admin,dc=example,dc=com',
            'password' => 'admin',
        ]));

        return $ldap;
    }
}
