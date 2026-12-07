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

namespace Causal\IgLdapSsoAuth\Tests\Functional\Service;

use Causal\IgLdapSsoAuth\Tests\Functional\AbstractLdapFunctionalTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * Functional test cases for \Causal\IgLdapSsoAuth\Service\AuthenticationService::getUser()
 * and authUser(), against an in-memory directory.
 */
class AuthenticationServiceLdapTest extends AbstractLdapFunctionalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->directory->addEntry([
            'dn' => 'uid=newton,ou=people,dc=example,dc=com',
            'cn' => 'Isaac Newton',
            'sn' => 'Newton',
            'mail' => 'newton@example.com',
            'userPassword' => 'gravity',
        ]);
        $this->insertConfiguration();
    }

    #[Test]
    public function userLoggingInWithValidCredentialsIsFoundAndCreated(): void
    {
        $service = $this->createAuthenticationService('FE', ['status' => 'login', 'uname' => 'newton', 'uident' => 'gravity']);

        $user = $service->getUser();

        self::assertIsArray($user);
        self::assertSame('newton', $user['username']);
        self::assertSame('newton@example.com', $user['email']);
        self::assertSame($user['uid'], $this->fetchRecord('fe_users', 'newton')['uid']);
    }

    #[Test]
    public function userLoggingInWithWrongPasswordIsNotFound(): void
    {
        $service = $this->createAuthenticationService('FE', ['status' => 'login', 'uname' => 'newton', 'uident' => 'wrong']);

        self::assertFalse($service->getUser());
        self::assertFalse($this->fetchRecord('fe_users', 'newton'));
    }

    #[Test]
    public function importedUserCanBeAuthenticatedByTheService(): void
    {
        $service = $this->createAuthenticationService('FE', ['status' => 'login', 'uname' => 'newton', 'uident' => 'gravity']);
        $user = $service->getUser();

        // The authentication chain then asks the service to check the found user
        $status = $service->authUser($user + ['tx_igldapssoauth_from' => 'ldap']);

        self::assertSame($service::STATUS_AUTHENTICATION_SUCCESS_BREAK, $status);
    }

    #[Test]
    public function backendLoginUsesTheBackendConfigurationAndTable(): void
    {
        $service = $this->createAuthenticationService('BE', ['status' => 'login', 'uname' => 'newton', 'uident' => 'gravity']);

        $user = $service->getUser();

        self::assertIsArray($user);
        self::assertSame('Isaac Newton', $this->fetchRecord('be_users', 'newton')['realName']);
        self::assertFalse($this->fetchRecord('fe_users', 'newton'));
    }

    #[Test]
    #[DataProvider('remoteUserProvider')]
    public function singleSignOnStripsTheDomainFromTheRemoteUser(string $remoteUser): void
    {
        $this->configureExtension(['enableFESSO' => '1']);
        $_SERVER['REMOTE_USER'] = $remoteUser;
        $service = $this->createAuthenticationService('FE', ['status' => '', 'uname' => '', 'uident' => '']);

        $user = $service->getUser();

        self::assertIsArray($user, 'Single sign-on for ' . $remoteUser);
        self::assertSame('newton', $user['username']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function remoteUserProvider(): array
    {
        return [
            'plain name' => ['newton'],
            'user principal name' => ['newton@example.com'],
            'down-level logon name' => ['EXAMPLE\\newton'],
        ];
    }

    #[Test]
    public function singleSignOnWithUnknownRemoteUserIsNotFound(): void
    {
        $this->configureExtension(['enableFESSO' => '1']);
        $_SERVER['REMOTE_USER'] = 'stranger@example.com';
        $service = $this->createAuthenticationService('FE', ['status' => '', 'uname' => '', 'uident' => '']);

        self::assertFalse($service->getUser());
    }

    #[Test]
    public function singleSignOnCanKeepTheDomainName(): void
    {
        $this->configureExtension(['enableFESSO' => '1', 'keepFESSODomainName' => '1']);
        $_SERVER['REMOTE_USER'] = 'newton@example.com';
        $service = $this->createAuthenticationService('FE', ['status' => '', 'uname' => '', 'uident' => '']);

        // The directory only knows "newton": with the domain kept, no user matches
        self::assertFalse($service->getUser());
    }
}
