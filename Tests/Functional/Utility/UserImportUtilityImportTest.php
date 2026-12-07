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

namespace Causal\IgLdapSsoAuth\Tests\Functional\Utility;

use Causal\IgLdapSsoAuth\Library\Authentication;
use Causal\IgLdapSsoAuth\Library\Configuration;
use Causal\IgLdapSsoAuth\Library\Ldap;
use Causal\IgLdapSsoAuth\Tests\Functional\AbstractLdapFunctionalTestCase;
use Causal\IgLdapSsoAuth\Utility\UserImportUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Functional test cases for the import of users with
 * \Causal\IgLdapSsoAuth\Utility\UserImportUtility, against an in-memory directory.
 */
class UserImportUtilityImportTest extends AbstractLdapFunctionalTestCase
{
    private UserImportUtility $subject;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory
            ->addEntry(['dn' => 'uid=newton,ou=people,dc=example,dc=com', 'cn' => 'Isaac Newton', 'sn' => 'Newton', 'mail' => 'newton@example.com'])
            ->addEntry(['dn' => 'uid=einstein,ou=people,dc=example,dc=com', 'cn' => 'Albert Einstein', 'sn' => 'Einstein', 'mail' => 'einstein@example.com'])
            ->addEntry(['dn' => 'uid=tesla,ou=people,dc=example,dc=com', 'cn' => 'Nikola Tesla', 'sn' => 'Tesla', 'mail' => 'tesla@example.com'])
            // Not a user of the configuration: outside of the base DN
            ->addEntry(['dn' => 'uid=robot,ou=machines,dc=example,dc=com', 'cn' => 'Robot', 'sn' => 'Robot', 'mail' => 'robot@example.com']);

        $this->createAuthenticationService();
        $this->subject = new UserImportUtility($this->insertConfiguration(), 'fe');
    }

    #[Test]
    public function usersAreFetchedFromLdapBelowTheConfiguredBaseDn(): void
    {
        $ldapUsers = $this->subject->fetchLdapUsers(false, $this->connect());

        self::assertEqualsCanonicalizing(
            ['uid=newton,ou=people,dc=example,dc=com', 'uid=einstein,ou=people,dc=example,dc=com', 'uid=tesla,ou=people,dc=example,dc=com'],
            array_column($ldapUsers, 'dn')
        );
    }

    #[Test]
    public function newUsersAreCreatedInTypo3(): void
    {
        $this->importAll();

        self::assertSame(3, $this->subject->getUsersAdded());
        self::assertSame(0, $this->subject->getUsersUpdated());
        $tesla = $this->fetchRecord('fe_users', 'tesla');
        self::assertIsArray($tesla);
        self::assertSame('tesla@example.com', $tesla['email']);
        self::assertSame('Nikola Tesla', $tesla['name']);
        self::assertSame('uid=tesla,ou=people,dc=example,dc=com', $tesla['tx_igldapssoauth_dn']);
        self::assertNotSame('', $tesla['password'], 'A random password is set');
        self::assertFalse($this->fetchRecord('fe_users', 'robot'));
    }

    #[Test]
    public function importedUsersAreUpdatedWhenImportedAgain(): void
    {
        $this->importAll();
        $this->directory->addEntry(['dn' => 'uid=tesla,ou=people,dc=example,dc=com', 'cn' => 'Nikola Tesla', 'sn' => 'Tesla', 'mail' => 'nikola@example.com']);

        $importer = new UserImportUtility($this->getConfiguration(1), 'fe');
        $this->importAll($importer);

        self::assertSame(0, $importer->getUsersAdded());
        self::assertSame(3, $importer->getUsersUpdated());
        self::assertSame('nikola@example.com', $this->fetchRecord('fe_users', 'tesla')['email']);
    }

    #[Test]
    #[DataProvider('restoreBehaviorProvider')]
    public function restoreBehaviorControlsWhatHappensToDisabledAndDeletedUsers(string $behavior, int $expectedDisabled, int $expectedDeleted): void
    {
        $this->importAll();
        $this->subject->disableUsers();
        $this->subject->deleteUsers();

        $importer = new UserImportUtility($this->getConfiguration(1), 'fe');
        $this->importAll($importer, $behavior);

        $user = $this->fetchRecord('fe_users', 'newton');
        self::assertSame($expectedDisabled, (int)$user['disable']);
        self::assertSame($expectedDeleted, (int)$user['deleted']);
    }

    /**
     * @return array<string, array{string, int, int}>
     */
    public static function restoreBehaviorProvider(): array
    {
        return [
            'both (default)' => ['both', 0, 0],
            'enable' => ['enable', 0, 1],
            'undelete' => ['undelete', 1, 0],
            'nothing' => ['nothing', 1, 1],
        ];
    }

    #[Test]
    public function usersOfAnotherConfigurationAreNotDisabled(): void
    {
        $this->importAll();
        GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('fe_users')
            ->update('fe_users', ['tx_igldapssoauth_id' => 99], ['username' => 'tesla']);

        $uids = $this->subject->disableUsers();

        self::assertCount(2, $uids);
        self::assertSame(0, (int)$this->fetchRecord('fe_users', 'tesla')['disable']);
    }

    private function connect(): Ldap
    {
        $ldap = GeneralUtility::makeInstance(Ldap::class);
        $ldap->connect(Configuration::getLdapConfiguration());

        return $ldap;
    }

    private function importAll(?UserImportUtility $importer = null, string $restoreBehavior = 'both'): void
    {
        $importer ??= $this->subject;
        $ldapUsers = $importer->fetchLdapUsers(false, $this->connect());
        $typo3Users = $importer->fetchTypo3Users($ldapUsers);

        // As the "ldap:import" command does: merge the LDAP data into the TYPO3 records, then import them
        $disableField = $GLOBALS['TCA'][$importer->getUserTable()]['ctrl']['enablecolumns']['disabled'];
        foreach ($ldapUsers as $i => $ldapUser) {
            $user = Authentication::merge($ldapUser, $typo3Users[$i], $importer->getConfiguration()['users']['mapping'], false, $disableField);
            $importer->import($user, $ldapUser, $restoreBehavior, $disableField);
        }
    }
}
