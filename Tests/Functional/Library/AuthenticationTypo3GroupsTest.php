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

namespace Causal\IgLdapSsoAuth\Tests\Functional\Library;

use Causal\IgLdapSsoAuth\Library\Authentication;
use Causal\IgLdapSsoAuth\Library\Configuration;
use Causal\IgLdapSsoAuth\Tests\Functional\AbstractLdapFunctionalTestCase;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Functional test cases for the lookup of the TYPO3 groups corresponding to LDAP groups
 * with \Causal\IgLdapSsoAuth\Library\Authentication::getTypo3Groups().
 */
class AuthenticationTypo3GroupsTest extends AbstractLdapFunctionalTestCase
{
    private const ALIAS_DN = 'cn=John Doe,ou=be,ou=typo3,ou=group1,ou=WWW,ou=IT-Services,dc=example,dc=com';

    private const GROUP_DN = 'ou=group1,ou=WWW,ou=IT-Services,dc=example,dc=com';

    private const TYPOSCRIPT_MAPPING = <<<'TYPOSCRIPT'
tx_igldapssoauth_dn {
  data = field:dn
  replacement.10 {
    search = #cn=.+,ou=be,ou=typo3,(ou=.+)#
    replace = ${1}
    useRegExp = 1
  }
}
TYPOSCRIPT;

    #[Test]
    public function existingGroupIsFoundWithTheDnOfTheLdapGroup(): void
    {
        $uid = $this->insertGroup('Staff', 'cn=staff,ou=groups,dc=example,dc=com');

        $groups = Authentication::getTypo3Groups([['dn' => 'cn=staff,ou=groups,dc=example,dc=com']], 'fe_groups', 0, $this->getMapping('title = <cn>'));

        self::assertCount(1, $groups);
        self::assertSame($uid, (int)$groups[0]['uid']);
    }

    #[Test]
    public function missingGroupIsReturnedAsFreshRecord(): void
    {
        $groups = Authentication::getTypo3Groups([['dn' => 'cn=staff,ou=groups,dc=example,dc=com']], 'fe_groups', 0, $this->getMapping('title = <cn>'));

        self::assertCount(1, $groups);
        self::assertEmpty($groups[0]['uid'] ?? null);
    }

    #[Test]
    public function existingGroupIsFoundWithTheDnComputedByTheMapping(): void
    {
        $uid = $this->insertGroup('group1', self::GROUP_DN);

        $groups = Authentication::getTypo3Groups([['dn' => self::ALIAS_DN]], 'be_groups', 0, $this->getMapping(self::TYPOSCRIPT_MAPPING));

        self::assertCount(1, $groups);
        self::assertSame($uid, (int)$groups[0]['uid']);
    }

    #[Test]
    public function groupIsNotFoundWithTheDnOfTheAliasWhenTheMappingComputesAnotherDn(): void
    {
        $this->insertGroup('Alias', self::ALIAS_DN);

        $groups = Authentication::getTypo3Groups([['dn' => self::ALIAS_DN]], 'be_groups', 0, $this->getMapping(self::TYPOSCRIPT_MAPPING));

        self::assertEmpty($groups[0]['uid'] ?? null);
    }

    #[Test]
    public function ldapGroupsStandingForTheSameGroupAreReducedToOne(): void
    {
        $ldapGroups = [
            ['dn' => self::ALIAS_DN],
            ['dn' => 'cn=Jimmy Newtron,ou=be,ou=typo3,ou=group1,ou=WWW,ou=IT-Services,dc=example,dc=com'],
            ['dn' => 'cn=Jimmy Newtron,ou=be,ou=typo3,ou=group2,ou=WWW,ou=IT-Services,dc=example,dc=com'],
            ['dn' => 'cn=Jane Roe,ou=lead,ou=be,ou=typo3,ou=group2,ou=WWW,ou=IT-Services,dc=example,dc=com'],
        ];

        $groups = Authentication::removeDuplicateLdapGroups($ldapGroups, $this->getMapping(self::TYPOSCRIPT_MAPPING));

        self::assertSame([$ldapGroups[0], $ldapGroups[2]], $groups);
    }

    #[Test]
    public function ldapGroupsHavingTheSameDnAreReducedToOneWithoutTypoScript(): void
    {
        $ldapGroups = [
            ['dn' => 'cn=staff,ou=groups,dc=example,dc=com'],
            ['dn' => 'cn=scientists,ou=groups,dc=example,dc=com'],
            ['dn' => 'CN=Staff,OU=groups,DC=example,DC=com'],
        ];

        $groups = Authentication::removeDuplicateLdapGroups($ldapGroups, $this->getMapping('title = <cn>'));

        self::assertSame([$ldapGroups[0], $ldapGroups[1]], $groups);
    }

    #[Test]
    public function groupIsLookedUpWithTheDnOfTheLdapGroupWhenCalledWithoutMapping(): void
    {
        $uid = $this->insertGroup('Staff', 'cn=staff,ou=groups,dc=example,dc=com');

        $groups = Authentication::getTypo3Groups([['dn' => 'cn=staff,ou=groups,dc=example,dc=com']], 'fe_groups', 0);

        self::assertSame($uid, (int)$groups[0]['uid']);
    }

    /**
     * @return array<string, mixed> Mapping as made by the configuration for groups
     */
    private function getMapping(string $mapping): array
    {
        $parsedMapping = Configuration::parseMapping($mapping);
        $parsedMapping['tx_igldapssoauth_dn'] = '<dn>';

        return $parsedMapping;
    }

    private function insertGroup(string $title, string $dn): int
    {
        $table = str_contains($dn, 'WWW') ? 'be_groups' : 'fe_groups';
        $connection = GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable($table);
        $connection->insert($table, ['pid' => 0, 'title' => $title, 'tx_igldapssoauth_dn' => $dn]);

        return (int)$connection->lastInsertId();
    }
}
