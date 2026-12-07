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

use Causal\IgLdapSsoAuth\Library\Configuration;
use Causal\IgLdapSsoAuth\Library\Ldap;
use Causal\IgLdapSsoAuth\Utility\LdapUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * Test cases for class \Causal\IgLdapSsoAuth\Library\Ldap, using an in-memory
 * directory (see Tests/Unit/Fixtures) in place of a real LDAP server.
 */
class LdapDirectoryTest extends UnitTestCase
{
    protected Ldap $subject;

    /** @var array<int|string, mixed> Result of the last (fake) LDAP search */
    protected array $data = [];

    /** @var array<string, mixed> */
    private array $originalConfiguration = [];

    protected function setUp(): void
    {
        parent::setUp();

        $ldapUtility = self::createStub(LdapUtility::class);
        $ldapUtility->method('bind')->willReturnCallback($this->bindExecuteCallback(...));
        $ldapUtility->method('search')->willReturnCallback($this->searchExecuteCallback(...));
        $ldapUtility->method('getEntries')->willReturnCallback(fn() => $this->data);
        $ldapUtility->method('getFirstEntry')->willReturnCallback(fn() => $this->data[0]);
        $ldapUtility->method('getDn')->willReturnCallback(fn() => $this->data[0]['dn']);
        $ldapUtility->method('getStatus')->willReturn(['bind' => ['diagnostic' => 'Invalid credentials']]);

        $this->subject = new Ldap($ldapUtility);

        // Configuration keeps its state in static properties: save it and start clean
        foreach (['mode', 'fe', 'be', 'ldap'] as $property) {
            $this->originalConfiguration[$property] = $this->configurationProperty($property)->getValue();
        }
        $this->configurationProperty('mode')->setValue(null, 'fe');
        $this->configurationProperty('fe')->setValue(null, ['SSOAuthentication' => false]);
        $this->configurationProperty('ldap')->setValue(null, ['binddn' => '', 'password' => '']);
    }

    protected function tearDown(): void
    {
        foreach ($this->originalConfiguration as $property => $value) {
            $this->configurationProperty($property)->setValue(null, $value);
        }
        parent::tearDown();
    }

    #[Test]
    #[DataProvider('usernamePasswordProvider')]
    public function validateUserReturnsEitherValidDnOrFalse(string $filter, ?string $username, ?string $password, string|false $expected): void
    {
        $result = $this->subject->validateUser($username, $password, 'cn=read-only-admin,dc=example,dc=com', $filter);
        self::assertSame($expected, $result);
    }

    public static function usernamePasswordProvider(): array
    {
        return [
            // Valid username/password using uid
            ['(uid={USERNAME})', 'newton', 'password', 'uid=newton,dc=example,dc=com'],
            ['(uid={USERNAME})', 'einstein', 'password', 'uid=einstein,dc=example,dc=com'],
            ['(uid={USERNAME})', 'tesla', 'password', 'uid=tesla,dc=example,dc=com'],
            ['(uid={USERNAME})', 'galieleo', 'password', 'uid=galieleo,dc=example,dc=com'],
            // Valid username/password using mail
            ['(mail={USERNAME})', 'newton@ldap.forumsys.com', 'password', 'uid=newton,dc=example,dc=com'],
            ['(mail={USERNAME})', 'einstein@ldap.forumsys.com', 'password', 'uid=einstein,dc=example,dc=com'],
            ['(mail={USERNAME})', 'tesla@ldap.forumsys.com', 'password', 'uid=tesla,dc=example,dc=com'],
            ['(mail={USERNAME})', 'galieleo@ldap.forumsys.com', 'password', 'uid=galieleo,dc=example,dc=com'],
            // Invalid username/password using uid
            ['(uid={USERNAME})', '', '', false],
            ['(uid={USERNAME})', '', 'password', false],
            ['(uid={USERNAME})', null, '', false],
            ['(uid={USERNAME})', 'newton', '', false],
            ['(uid={USERNAME})', 'einstein', 'invalid password', false],
            // Invalid username/password using mail
            ['(mail={USERNAME})', '', '', false],
            ['(mail={USERNAME})', '', 'password', false],
            ['(mail={USERNAME})', null, '', false],
            ['(mail={USERNAME})', 'newton@ldap.forumsys.com', '', false],
            ['(mail={USERNAME})', 'einstein@ldap.forumsys.com', 'invalid password', false],
            // null password using uid (no SSO here)
            ['(uid={USERNAME})', '', null, false],
            ['(uid={USERNAME})', null, null, false],
            ['(uid={USERNAME})', 'newton', null, false],
            ['(uid={USERNAME})', 'einstein', null, false],
            ['(uid={USERNAME})', 'tesla', null, false],
            ['(uid={USERNAME})', 'galieleo', null, false],
        ];
    }

    #[Test]
    #[DataProvider('usernameSsoProvider')]
    public function validateUserSupportsSso(string $filter, ?string $username, string|false $expected): void
    {
        $this->configurationProperty('fe')->setValue(null, ['SSOAuthentication' => true]);

        $result = $this->subject->validateUser($username, null, 'cn=read-only-admin,dc=example,dc=com', $filter);
        self::assertSame($expected, $result);
    }

    public static function usernameSsoProvider(): array
    {
        return [
            // Valid username using uid
            ['(uid={USERNAME})', 'newton', 'uid=newton,dc=example,dc=com'],
            ['(uid={USERNAME})', 'einstein', 'uid=einstein,dc=example,dc=com'],
            ['(uid={USERNAME})', 'tesla', 'uid=tesla,dc=example,dc=com'],
            ['(uid={USERNAME})', 'galieleo', 'uid=galieleo,dc=example,dc=com'],
            // Valid username using mail
            ['(mail={USERNAME})', 'newton@ldap.forumsys.com', 'uid=newton,dc=example,dc=com'],
            ['(mail={USERNAME})', 'einstein@ldap.forumsys.com', 'uid=einstein,dc=example,dc=com'],
            ['(mail={USERNAME})', 'tesla@ldap.forumsys.com', 'uid=tesla,dc=example,dc=com'],
            ['(mail={USERNAME})', 'galieleo@ldap.forumsys.com', 'uid=galieleo,dc=example,dc=com'],
            // Invalid username using uid
            ['(uid={USERNAME})', '', false],
            ['(uid={USERNAME})', null, false],
            ['(uid={USERNAME})', 'invalid-username', false],
            // Invalid username using mail
            ['(mail={USERNAME})', '', false],
            ['(mail={USERNAME})', null, false],
            ['(mail={USERNAME})', 'invalid-username', false],
        ];
    }

    #[Test]
    public function validateUserWithoutPasswordFailsWhenSsoIsDisabled(): void
    {
        $result = $this->subject->validateUser('newton', null, 'cn=read-only-admin,dc=example,dc=com', '(uid={USERNAME})');
        self::assertFalse($result);
    }

    #[Test]
    public function validateUserRecordsDiagnosticOnInvalidPassword(): void
    {
        $this->subject->validateUser('newton', 'wrong', 'cn=read-only-admin,dc=example,dc=com', '(uid={USERNAME})');
        self::assertSame('Invalid credentials', $this->subject->getLastBindDiagnostic());
    }

    #[Test]
    public function validateUserRecordsDiagnosticOnEmptyPassword(): void
    {
        $this->subject->validateUser('newton', '', 'cn=read-only-admin,dc=example,dc=com', '(uid={USERNAME})');
        self::assertSame('Empty password provided!', $this->subject->getLastBindDiagnostic());
    }

    #[Test]
    public function validateUserEscapesFilterInjection(): void
    {
        // "*" must be escaped, otherwise the filter would match every entry
        $result = $this->subject->validateUser('*', 'password', 'cn=read-only-admin,dc=example,dc=com', '(uid={USERNAME})');
        self::assertFalse($result);
    }

    #[Test]
    public function searchReturnsEmptyArrayForInvalidBaseDn(): void
    {
        self::assertSame([], $this->subject->search('cn=INVALID,dc=example,dc=com'));
    }

    #[Test]
    public function searchUsersReturnsResultsForValidBaseDn(): void
    {
        $users = $this->subject->search('cn=read-only-admin,dc=example,dc=com', '(uid=*)');
        self::assertSame(9, $users['count']);
        unset($users['count']);
        self::assertCount(9, $users);
    }

    #[Test]
    public function searchUsersReturnsExactlyOneResult(): void
    {
        $user = $this->subject->search('cn=read-only-admin,dc=example,dc=com', '(uid=*)', [], true);
        self::assertSame('uid=newton,dc=example,dc=com', $user['dn']);
    }

    #[Test]
    public function searchGroupsReturnsResultsForValidBaseDn(): void
    {
        $groups = $this->subject->search('cn=read-only-admin,dc=example,dc=com', '(ou=*)');
        self::assertSame(3, $groups['count']);
        unset($groups['count']);
        self::assertCount(3, $groups);
    }

    #[Test]
    public function searchGroupsReturnsExactlyOneResult(): void
    {
        $group = $this->subject->search('cn=read-only-admin,dc=example,dc=com', '(ou=*)', [], true);
        self::assertSame('ou=mathematicians,dc=example,dc=com', $group['dn']);
    }

    protected function bindExecuteCallback(?string $dn, ?string $password): bool
    {
        return ($this->data[0]['dn'] ?? null) === $dn && $password === 'password';
    }

    protected function searchExecuteCallback(?string $baseDn, ?string $filter): bool
    {
        $success = false;
        if ($baseDn === 'cn=read-only-admin,dc=example,dc=com') {
            // WARNING: support only for single condition "(key=value)"
            [$key, $searchValue] = explode('=', substr($filter, 1, -1), 2);
            $file = ($key === 'ou') ? 'Groups.json' : 'Users.json';
            $rows = $this->loadData($file);
            unset($rows['count']);

            $this->data = ['count' => 0];
            foreach ($rows as $row) {
                $testRow = $row;
                if (!isset($testRow[$key]) && !empty($testRow['dn'])) {
                    [$firstSegment] = explode(',', $testRow['dn'], 2);
                    [$firstSegmentKey, $value] = explode('=', $firstSegment, 2);
                    $testRow[$firstSegmentKey] = $value;
                }

                $match = false;
                if (isset($testRow[$key])) {
                    $match = ($searchValue === '*' || $testRow[$key] === $searchValue);
                    if (!$match && is_array($testRow[$key])) {
                        $values = $testRow[$key];
                        unset($values['count']);
                        for ($i = 0; $i < count($values) && !$match; $i++) {
                            $match |= $values[$i] === $searchValue;
                        }
                    }
                }

                if ($match) {
                    $this->data[] = $row;
                    $this->data['count']++;
                }
            }

            $success = $this->data['count'] > 0;
        }
        return $success;
    }

    /**
     * @return array<int|string, mixed>
     */
    private function loadData(string $file): array
    {
        $json = file_get_contents(__DIR__ . '/../Fixtures/' . $file);
        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    private function configurationProperty(string $name): \ReflectionProperty
    {
        return new \ReflectionProperty(Configuration::class, $name);
    }
}
