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
use Causal\IgLdapSsoAuth\Tests\Functional\AbstractLdapFunctionalTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Functional test cases for the LDAP authentication of class
 * \Causal\IgLdapSsoAuth\Library\Authentication, against an in-memory directory.
 */
class AuthenticationLdapTest extends AbstractLdapFunctionalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->directory
            ->addEntry([
                'dn' => 'uid=newton,ou=people,dc=example,dc=com',
                'objectClass' => ['inetOrgPerson', 'top'],
                'cn' => 'Isaac Newton',
                'sn' => 'Newton',
                'mail' => 'newton@example.com',
                'userPassword' => 'gravity',
            ])
            ->addEntry([
                'dn' => 'uid=einstein,ou=people,dc=example,dc=com',
                'objectClass' => ['inetOrgPerson', 'top'],
                'cn' => 'Albert Einstein',
                'sn' => 'Einstein',
                'mail' => 'einstein@example.com',
                'userPassword' => 'relativity',
            ]);

        $this->createAuthenticationService();
        $this->initializeConfiguration($this->insertConfiguration());
    }

    #[Test]
    public function validCredentialsCreateTheTypo3User(): void
    {
        $result = Authentication::ldapAuthenticate('newton', 'gravity');

        self::assertIsArray($result, Authentication::getLastAuthenticationDiagnostic());
        $user = $this->fetchRecord('fe_users', 'newton');
        self::assertIsArray($user);
        self::assertSame('newton@example.com', $user['email']);
        self::assertSame('Isaac Newton', $user['name']);
        self::assertSame('Newton', $user['last_name']);
        self::assertSame('uid=newton,ou=people,dc=example,dc=com', $user['tx_igldapssoauth_dn']);
        self::assertSame(1, (int)$user['tx_igldapssoauth_id']);
    }

    #[Test]
    public function wrongPasswordIsRejectedAndNoUserIsCreated(): void
    {
        $result = Authentication::ldapAuthenticate('newton', 'wrong');

        self::assertFalse($result);
        self::assertSame('Invalid credentials', Authentication::getLastAuthenticationDiagnostic());
        self::assertFalse($this->fetchRecord('fe_users', 'newton'));
    }

    #[Test]
    public function unknownUserIsRejected(): void
    {
        self::assertFalse(Authentication::ldapAuthenticate('nobody', 'secret'));
        self::assertFalse($this->fetchRecord('fe_users', 'nobody'));
    }

    #[Test]
    public function usernameIsEscapedInTheSearchFilter(): void
    {
        // A wildcard must not match every user
        self::assertFalse(Authentication::ldapAuthenticate('*', 'gravity'));
        self::assertFalse(Authentication::ldapAuthenticate('newton)(uid=*', 'gravity'));
    }

    #[Test]
    public function existingUserIsUpdatedFromLdap(): void
    {
        Authentication::ldapAuthenticate('newton', 'gravity');
        $this->directory->addEntry([
            'dn' => 'uid=newton,ou=people,dc=example,dc=com',
            'cn' => 'Sir Isaac Newton',
            'sn' => 'Newton',
            'mail' => 'isaac@example.com',
            'userPassword' => 'gravity',
        ]);

        $result = Authentication::ldapAuthenticate('newton', 'gravity');

        self::assertIsArray($result);
        self::assertSame('isaac@example.com', $this->fetchRecord('fe_users', 'newton')['email']);
    }

    #[Test]
    public function usernameCanBeForcedToLowerCase(): void
    {
        $this->configureExtension(['forceLowerCaseUsername' => '1']);
        $this->initializeConfiguration($this->getConfiguration(1));

        $result = Authentication::ldapAuthenticate('NEWTON', 'gravity');

        self::assertIsArray($result);
        self::assertIsArray($this->fetchRecord('fe_users', 'newton'));
    }

    #[Test]
    public function singleSignOnAcceptsAKnownUserWithoutPassword(): void
    {
        $this->configureExtension(['enableFESSO' => '1']);
        $this->initializeConfiguration($this->getConfiguration(1));

        $result = Authentication::ldapAuthenticate('einstein', null);

        self::assertIsArray($result);
        self::assertSame('einstein@example.com', $this->fetchRecord('fe_users', 'einstein')['email']);
    }

    #[Test]
    public function withoutSingleSignOnAMissingPasswordIsRejected(): void
    {
        self::assertFalse(Authentication::ldapAuthenticate('einstein', null));
    }

    #[Test]
    public function unreachableServerIsReportedAndRejected(): void
    {
        $this->directory->setReachable(false);

        self::assertFalse(Authentication::ldapAuthenticate('newton', 'gravity'));
        self::assertFalse($this->fetchRecord('fe_users', 'newton'));
    }
}
