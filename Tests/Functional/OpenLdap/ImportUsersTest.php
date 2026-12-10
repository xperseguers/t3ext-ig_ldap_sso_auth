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

use Causal\IgLdapSsoAuth\Command\ImportUsers;
use Causal\IgLdapSsoAuth\Domain\Repository\ConfigurationRepository;
use Causal\IgLdapSsoAuth\Tests\Functional\AbstractLdapFunctionalTestCase;
use Causal\IgLdapSsoAuth\Tests\Support\OpenLdapTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Functional test cases for the import of users and groups with the command
 * \Causal\IgLdapSsoAuth\Command\ImportUsers against a real OpenLDAP server
 * (see Build/openldap).
 */
#[Group('openldap')]
class ImportUsersTest extends AbstractLdapFunctionalTestCase
{
    use OpenLdapTestTrait;

    protected function usesFakeDirectory(): bool
    {
        return false;
    }

    public static function setUpBeforeClass(): void
    {
        // Skipping the whole class also spares the (slow) setup of the test instance
        static::skipUnlessOpenLdapIsAvailable();
        parent::setUpBeforeClass();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->createAuthenticationService();
        $this->insertConfiguration([
            'ldap_host' => $this->getOpenLdapHost(),
            'ldap_port' => $this->getOpenLdapPort(),
            'ldap_binddn' => 'cn=reader,dc=example,dc=com',
            'ldap_password' => 'reader',
            'fe_groups_basedn' => 'ou=groups,dc=example,dc=com',
            'fe_groups_filter' => '(&(objectClass=groupOfNames)(member={USERDN}))',
            'fe_groups_mapping' => "pid = 0\ntitle = <cn>",
        ]);
    }

    #[Test]
    public function usersAndTheirGroupsAreImported(): void
    {
        $exitCode = $this->import();

        self::assertSame(Command::SUCCESS, $exitCode);
        $einstein = $this->fetchRecord('fe_users', 'einstein');
        self::assertIsArray($einstein);
        self::assertSame('einstein@example.com', $einstein['email']);
        self::assertSame('Albert Einstein', $einstein['name']);
        self::assertSame('uid=einstein,ou=people,dc=example,dc=com', $einstein['tx_igldapssoauth_dn']);
        self::assertIsArray($this->fetchRecord('fe_users', 'newton'));
        self::assertIsArray($this->fetchRecord('fe_users', 'tesla'));
        // Nobody outside of the configured base DN
        self::assertFalse($this->fetchRecord('fe_users', 'bulk001'));

        $scientists = $this->fetchRecord('fe_groups', 'scientists');
        $staff = $this->fetchRecord('fe_groups', 'staff');
        self::assertIsArray($scientists);
        self::assertIsArray($staff);
        self::assertEqualsCanonicalizing(
            [(int)$scientists['uid'], (int)$staff['uid']],
            GeneralUtility::intExplode(',', $einstein['usergroup'])
        );
        self::assertSame((string)$scientists['uid'], $this->fetchRecord('fe_users', 'newton')['usergroup']);
        self::assertSame('', (string)$this->fetchRecord('fe_users', 'tesla')['usergroup']);
    }

    #[Test]
    public function importCanBeRepeated(): void
    {
        self::assertSame(Command::SUCCESS, $this->import());
        $uid = $this->fetchRecord('fe_users', 'newton')['uid'];

        self::assertSame(Command::SUCCESS, $this->import());

        self::assertSame($uid, $this->fetchRecord('fe_users', 'newton')['uid']);
    }

    #[Test]
    public function allUsersAreImportedBeyondTheSizeLimitOfTheServer(): void
    {
        // 600 users in the directory while the server returns at most 500 entries per page
        $this->insertConfiguration([
            'name' => 'Bulk',
            'ldap_host' => $this->getOpenLdapHost(),
            'ldap_port' => $this->getOpenLdapPort(),
            'ldap_binddn' => 'cn=bulkreader,dc=example,dc=com',
            'ldap_password' => 'bulkreader',
            'fe_users_basedn' => 'ou=bulk,dc=example,dc=com',
            'fe_users_filter' => '(uid={USERNAME})',
        ]);

        self::assertSame(Command::SUCCESS, $this->import());

        self::assertIsArray($this->fetchRecord('fe_users', 'bulk001'));
        self::assertIsArray($this->fetchRecord('fe_users', 'bulk600'));
    }

    private function import(): int
    {
        $command = new ImportUsers(GeneralUtility::makeInstance(ConfigurationRepository::class), new NullLogger());

        return (new CommandTester($command))->execute(['configuration' => 'all', '--context' => 'fe']);
    }
}
