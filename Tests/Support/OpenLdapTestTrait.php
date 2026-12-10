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

namespace Causal\IgLdapSsoAuth\Tests\Support;

/**
 * Helper for the tests running against a real OpenLDAP server, see Build/openldap.
 *
 * Such tests are skipped unless the environment variable LDAP_HOST is set (and LDAP_PORT
 * if the server does not listen on the default port 389).
 */
trait OpenLdapTestTrait
{
    protected static function skipUnlessOpenLdapIsAvailable(): void
    {
        if (!extension_loaded('ldap')) {
            self::markTestSkipped('The PHP extension "ldap" is not available.');
        }
        if ((string)getenv('LDAP_HOST') === '') {
            self::markTestSkipped('Set LDAP_HOST to run the tests against an OpenLDAP server, see Build/openldap.');
        }
    }

    protected function getOpenLdapHost(): string
    {
        return (string)getenv('LDAP_HOST');
    }

    protected function getOpenLdapPort(): int
    {
        return (int)(getenv('LDAP_PORT') ?: 389);
    }
}
