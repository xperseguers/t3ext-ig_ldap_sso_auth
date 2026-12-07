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
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Frontend\ContentObject\RegisterStack;

/**
 * Functional test cases for class \Causal\IgLdapSsoAuth\Library\Authentication.
 */
class AuthenticationTest extends \TYPO3\TestingFramework\Core\Functional\FunctionalTestCase
{
    protected array $testExtensionsToLoad = [
        'causal/ig_ldap_sso_auth',
    ];

    /** @var array */
    protected $ldapUserFixture;

    /** @var array */
    protected $ldapGroupFixture;

    /** @var array */
    protected $typo3UserFixture;

    /** @var array */
    protected $typo3GroupFixture;

    protected function setUp(): void
    {
        parent::setUp();

        // TYPO3 v12 needs a site to bootstrap the lightweight frontend controller used for stdWrap
        $sitePath = $this->instancePath . '/typo3conf/sites/test';
        GeneralUtility::mkdir_deep($sitePath);
        file_put_contents($sitePath . '/config.yaml', "rootPageId: 1\nbase: 'https://example.com/'\nlanguages:\n  -\n    languageId: 0\n    title: English\n    locale: en_US.UTF-8\n    base: /\n");

        // Nested content objects (e.g., "split") require a PSR-7 request
        $request = (new ServerRequest('https://example.com/', 'GET'))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_FE);
        if (class_exists(RegisterStack::class)) {
            // TYPO3 v14+: "split" uses the register stack from the frontend request
            $request = $request->withAttribute('frontend.register.stack', new RegisterStack());
        }
        $GLOBALS['TYPO3_REQUEST'] = $request;

        $this->ldapUserFixture = [
            'dn' => 'uid=newton,dc=example,dc=com',
            0 => 'sn',
            'sn' => [
                0 => 'Newton',
                'count' => 1,
            ],
            1 => 'cn',
            'cn' => [
                0 => 'Isaac Newton',
                'count' => 1,
            ],
            2 => 'objectClass',
            'objectclass' => [
                0 => 'inetOrgPerson',
                1 => 'organizationalPerson',
                2 => 'person',
                3 => 'top',
            ],
            3 => 'uid',
            'uid' => [
                0 => 'newton',
                'count' => 1,
            ],
            4 => 'mail',
            'mail' => [
                0 => 'newton@ldap.forumsys.com',
                'count' => 1,
            ],
            5 => 'l',
            'l' => [
                0 => 'Woolsthorpe-by-Colsterworth',
                'count' => 1,
            ],
            6 => 'postalCode',
            'postalcode' => [
                0 => 'NG33',
                'count' => 1,
            ],
            7 => 'street',
            'street' => [
                0 => 'Woolsthorpe Manor',
                'count' => 1,
            ],
            8 => 'c',
            'c' => [
                0 => 'EN',
                'count' => 1,
            ],
            9 => 'co',
            'co' => [
                0 => 'England',
                'count' => 1,
            ],
        ];

        $this->ldapGroupFixture = [
            'dn' => 'ou=scientists,dc=example,dc=com',
            0 => 'uniqueMember',
            'uniquemember' => [
                0 => 'uid=einstein,dc=example,dc=com',
                1 => 'uid=galieleo,dc=example,dc=com',
                2 => 'uid=tesla,dc=example,dc=com',
                3 => 'uid=newton,dc=example,dc=com',
                'count' => 4,
            ],
            1 => 'ou',
            'ou' => [
                0 => 'scientists',
                'count' => 1,
            ],
            2 => 'cn',
            'cn' => [
                0 => 'Scientists',
                'count' => 1,
            ],
            3 => 'objectClass',
            'objectclass' => [
                0 => 'groupOfUniqueNames',
                1 => 'top',
                'count' => 2,
            ],
        ];

        $this->typo3UserFixture = [
            'pid' => 0,
            'tstamp' => 0,
            'username' => '',
            'password' => '',
            'usergroup' => '',
            'name' => '',
            'first_name' => '',
            'last_name' => '',
            'address' => '',
            'telephone' => '',
            'email' => '',
            'title' => '',
            'zip' => '',
            'city' => '',
            'country' => '',
            'www' => '',
            'company' => '',
            'tx_igldapssoauth_dn' => '',
        ];

        $this->typo3GroupFixture = [
            'pid' => 0,
            'tstamp' => 0,
            'title' => '',
            'description' => '',
            'subgroup' => null,
            'tx_igldapssoauth_dn' => '',
        ];
    }

    #[Test]
    public function canMapFieldsWithStaticValues()
    {
        $mapping = <<<EOT
            pid = 1
            username = MY USERNAME
            name = MY NAME
            first_name = MY FIRST NAME
            last_name = MY LAST NAME
            address = MY ADDRESS
            telephone = MY TELEPHONE
            email = MY EMAIL
            title = MY TITLE
            zip = MY ZIP
            city = MY CITY
            country = MY COUNTRY
            www = MY WWW
            company = MY COMPANY
EOT;

        $expected = [
            'pid' => '1',
            'tstamp' => 0,
            'username' => 'MY USERNAME',
            'password' => '',
            'usergroup' => '',
            'name' => 'MY NAME',
            'first_name' => 'MY FIRST NAME',
            'last_name' => 'MY LAST NAME',
            'address' => 'MY ADDRESS',
            'telephone' => 'MY TELEPHONE',
            'email' => 'MY EMAIL',
            'title' => 'MY TITLE',
            'zip' => 'MY ZIP',
            'city' => 'MY CITY',
            'country' => 'MY COUNTRY',
            'www' => 'MY WWW',
            'company' => 'MY COMPANY',
            'tx_igldapssoauth_dn' => '',
        ];

        $mapping = Configuration::parseMapping($mapping);
        $user = Authentication::merge($this->ldapUserFixture, $this->typo3UserFixture, $mapping);

        self::assertEquals($expected, $user);
    }

    #[Test]
    public function canMapEmail()
    {
        $mapping = <<<EOT
            email = <mail>
EOT;

        $mapping = Configuration::parseMapping($mapping);
        $user = Authentication::merge($this->ldapUserFixture, $this->typo3UserFixture, $mapping);

        self::assertEquals('newton@ldap.forumsys.com', $user['email']);
    }

    #[Test]
    public function canMapToCurrentTimestamp()
    {
        // Just to be sure of the actual value
        $GLOBALS['EXEC_TIME'] = time();

        $mapping = <<<EOT
            tstamp = {DATE}
EOT;

        $mapping = Configuration::parseMapping($mapping);
        $user = Authentication::merge($this->ldapUserFixture, $this->typo3UserFixture, $mapping);

        self::assertEquals($GLOBALS['EXEC_TIME'], $user['tstamp']);
    }

    #[Test]
    public function canMapLdapAttributes()
    {
        $mapping = <<<EOT
name = <cn>
last_name = <sn>
city = <l>
tx_igldapssoauth_dn = <dn>
EOT;

        $mapping = Configuration::parseMapping($mapping);
        $user = Authentication::merge($this->ldapUserFixture, $this->typo3UserFixture, $mapping);

        self::assertEquals('Isaac Newton', $user['name']);
        self::assertEquals('Newton', $user['last_name']);
        self::assertEquals('Woolsthorpe-by-Colsterworth', $user['city']);
        self::assertEquals('uid=newton,dc=example,dc=com', $user['tx_igldapssoauth_dn']);
    }

    #[Test]
    public function canMapMixCasedAttribute()
    {
        $mapping = <<<EOT
            // Actual LDAP attribute is "postalcode" (lowercase)
            zip = <postalCode>
EOT;

        $mapping = Configuration::parseMapping($mapping);
        $user = Authentication::merge($this->ldapUserFixture, $this->typo3UserFixture, $mapping);

        self::assertEquals('NG33', $user['zip']);
    }

    #[Test]
    public function canCombineAttributes()
    {
        $mapping = <<<EOT
            address = <street>, <postalCode> <l>, <co>
EOT;

        $mapping = Configuration::parseMapping($mapping);
        $user = Authentication::merge($this->ldapUserFixture, $this->typo3UserFixture, $mapping);

        self::assertEquals('Woolsthorpe Manor, NG33 Woolsthorpe-by-Colsterworth, England', $user['address']);
    }

    #[Test]
    public function canMapToArbitraryFields()
    {
        $mapping = <<<EOT
            custom_field = <l>
            custom_field2 = <l> (<postalCode>)
EOT;

        $mapping = Configuration::parseMapping($mapping);
        $user = Authentication::merge($this->ldapUserFixture, $this->typo3UserFixture, $mapping);

        self::assertArrayHasKey('__extraData', $user);

        $expectedData = [
            'custom_field' => 'Woolsthorpe-by-Colsterworth',
            'custom_field2' => 'Woolsthorpe-by-Colsterworth (NG33)',
        ];

        self::assertEquals($expectedData, $user['__extraData']);
    }

    #[Test]
    public function canWrapFieldWithTypoScript()
    {
        $mapping = <<<EOT
            last_name = <sn>
            last_name.wrap = |-suffix
EOT;

        $expected = $this->typo3UserFixture;
        $expected['last_name'] = 'Newton-suffix';

        $mapping = Configuration::parseMapping($mapping);
        $user = Authentication::merge($this->ldapUserFixture, $this->typo3UserFixture, $mapping);

        self::assertEquals($expected, $user);
    }

    #[Test]
    public function canCombineMultiValuedAttribute()
    {
        $mapping = <<<EOT
            # Populate the "value" of usergroup with every object class attribute from LDAP
            # These LDAP values are automatically pre-processed and separated by a line-feed ("\n")
            usergroup {
                field = objectclass
                split {
                    token.char = 10
                    cObjNum = 1
                    1.current = 1
                    1.noTrimWrap = ||, |
                }
                substring = 0,-2
            }
EOT;

        $mapping = Configuration::parseMapping($mapping);
        $user = Authentication::merge($this->ldapUserFixture, $this->typo3UserFixture, $mapping);

        self::assertEquals('inetOrgPerson, organizationalPerson, person, top', $user['usergroup']);
    }

    #[Test]
    public function canExtractGivenNameFromFullName()
    {
        $mapping = <<<EOT
            first_name = <cn>
            # Extract everything up to the last blank space
            first_name.replacement.10 {
                search = /^(.*) ([^ ]+)$/
                replace = $1
                useRegExp = 1
            }
EOT;

        $mapping = Configuration::parseMapping($mapping);
        $user = Authentication::merge($this->ldapUserFixture, $this->typo3UserFixture, $mapping);

        self::assertEquals('Isaac', $user['first_name']);
    }

    #[Test]
    public function parentGroupIsNotMerged()
    {
        $mapping = <<<EOT
            pid = 1
            title = <cn>
            description = LDAP Group <cn>
            parentGroup = <memberOf>
EOT;

        $expected = $this->typo3GroupFixture;
        $expected['pid'] = '1';
        $expected['title'] = 'Scientists';
        $expected['description'] = 'LDAP Group Scientists';

        $mapping = Configuration::parseMapping($mapping);
        $group = Authentication::merge($this->ldapGroupFixture, $this->typo3GroupFixture, $mapping);

        self::assertEquals($expected, $group);
    }
}
