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

namespace Causal\IgLdapSsoAuth\Tests\Functional\Command;

namespace Causal\IgLdapSsoAuth\Tests\Functional\Command;

use Causal\IgLdapSsoAuth\Command\ImportUsers;
use Causal\IgLdapSsoAuth\Domain\Repository\ConfigurationRepository;
use Causal\IgLdapSsoAuth\Tests\Functional\AbstractLdapFunctionalTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Functional test cases for the handling of groups by the command
 * \Causal\IgLdapSsoAuth\Command\ImportUsers, against an in-memory directory.
 */
class ImportUsersGroupsTest extends AbstractLdapFunctionalTestCase
{
    /**
     * @return array<string, array{string, string, string}>
     */
    public static function contexts(): array
    {
        return [
            'frontend' => ['fe', 'fe_users', 'fe_groups'],
            'backend' => ['be', 'be_users', 'be_groups'],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory
            ->addEntry(['dn' => 'uid=newton,ou=people,dc=example,dc=com', 'cn' => 'Isaac Newton', 'sn' => 'Newton', 'mail' => 'newton@example.com'])
            ->addEntry(['dn' => 'uid=einstein,ou=people,dc=example,dc=com', 'cn' => 'Albert Einstein', 'sn' => 'Einstein', 'mail' => 'einstein@example.com'])
            ->addEntry(['dn' => 'cn=scientists,ou=groups,dc=example,dc=com', 'objectClass' => 'groupOfNames', 'member' => ['uid=newton,ou=people,dc=example,dc=com', 'uid=einstein,ou=people,dc=example,dc=com']])
            ->addEntry(['dn' => 'cn=staff,ou=groups,dc=example,dc=com', 'objectClass' => 'groupOfNames', 'member' => ['uid=einstein,ou=people,dc=example,dc=com']]);

        $this->createAuthenticationService();
        $groups = [
            'groups_basedn' => 'ou=groups,dc=example,dc=com',
            'groups_filter' => '(&(objectClass=groupOfNames)(member={USERDN}))',
            'groups_mapping' => "pid = 0\ntitle = <cn>",
        ];
        $this->insertConfiguration([
            'fe_users_filter' => '(uid={USERNAME})',
            'be_users_filter' => '(uid={USERNAME})',
        ] + array_combine(
            array_map(static fn(string $key): string => 'fe_' . $key, array_keys($groups)),
            $groups
        ) + array_combine(
            array_map(static fn(string $key): string => 'be_' . $key, array_keys($groups)),
            $groups
        ));
    }

    #[Test]
    #[DataProvider('contexts')]
    public function groupsAreCreatedAndAssignedByDefault(string $context, string $userTable, string $groupTable): void
    {
        $this->import($context);

        $scientists = $this->fetchRecord($groupTable, 'scientists');
        $staff = $this->fetchRecord($groupTable, 'staff');
        self::assertIsArray($scientists);
        self::assertIsArray($staff);
        self::assertSame((string)$scientists['uid'], $this->fetchRecord($userTable, 'newton')['usergroup']);
        self::assertEqualsCanonicalizing(
            [(int)$scientists['uid'], (int)$staff['uid']],
            GeneralUtility::intExplode(',', $this->fetchRecord($userTable, 'einstein')['usergroup'])
        );
    }

    #[Test]
    #[DataProvider('contexts')]
    public function usersAreImportedWithoutCreatingGroupsWhenSynchronizationIsDisabled(string $context, string $userTable, string $groupTable): void
    {
        $this->configureExtension([
            'TYPO3FEGroupsNotSynchronize' => '1',
            'TYPO3BEGroupsNotSynchronize' => '1',
        ]);

        $this->import($context);

        self::assertIsArray($this->fetchRecord($userTable, 'newton'));
        self::assertIsArray($this->fetchRecord($userTable, 'einstein'));
        self::assertFalse($this->fetchRecord($groupTable, 'scientists'));
        self::assertFalse($this->fetchRecord($groupTable, 'staff'));
        self::assertSame('', (string)$this->fetchRecord($userTable, 'einstein')['usergroup']);
    }

    #[Test]
    #[DataProvider('contexts')]
    public function existingGroupsAreStillAssignedWhenSynchronizationIsDisabled(string $context, string $userTable, string $groupTable): void
    {
        $this->configureExtension([
            'TYPO3FEGroupsNotSynchronize' => '1',
            'TYPO3BEGroupsNotSynchronize' => '1',
        ]);
        $connection = GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable($groupTable);
        $connection->insert($groupTable, ['pid' => 0, 'title' => 'Staff (local)', 'tx_igldapssoauth_dn' => 'cn=staff,ou=groups,dc=example,dc=com']);
        $staffUid = (int)$connection->lastInsertId();

        $this->import($context);

        self::assertSame((string)$staffUid, $this->fetchRecord($userTable, 'einstein')['usergroup']);
        self::assertSame('', (string)$this->fetchRecord($userTable, 'newton')['usergroup']);
        self::assertFalse($this->fetchRecord($groupTable, 'scientists'));
        self::assertSame('Staff (local)', $this->fetchRecord($groupTable, 'Staff (local)')['title']);
    }

    private function import(string $context): void
    {
        $command = new ImportUsers(GeneralUtility::makeInstance(ConfigurationRepository::class), new NullLogger());
        $tester = new CommandTester($command);

        self::assertSame(Command::SUCCESS, $tester->execute(['configuration' => 'all', '--context' => $context]), $tester->getDisplay());
    }
}
