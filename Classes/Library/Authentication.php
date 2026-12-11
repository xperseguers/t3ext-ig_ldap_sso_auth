<?php

declare(strict_types=1);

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

namespace Causal\IgLdapSsoAuth\Library;

use Causal\IgLdapSsoAuth\Domain\Repository\ConfigurationRepository;
use Causal\IgLdapSsoAuth\Domain\Repository\Typo3GroupRepository;
use Causal\IgLdapSsoAuth\Domain\Repository\Typo3UserRepository;
use Causal\IgLdapSsoAuth\Event\AfterComputeUserGroupsEvent;
use Causal\IgLdapSsoAuth\Service\AuthenticationService;
use Causal\IgLdapSsoAuth\Utility\CompatUtility;
use Causal\IgLdapSsoAuth\Utility\NotificationUtility;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Domain\Repository\PageRepository;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Log\LogManager;
use TYPO3\CMS\Core\Routing\PageArguments;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;
use TYPO3\CMS\Frontend\Controller\TypoScriptFrontendController;

/**
 * Class Authentication for the 'ig_ldap_sso_auth' extension.
 *
 * @author      Michael Gagnon <mgagnon@infoglobe.ca>
 */
class Authentication
{
    /**
     * @var array<string, mixed>
     */
    protected static $config;
    /**
     * @var string
     */
    protected static $lastAuthenticationDiagnostic = '';

    /**
     * @var AuthenticationService|null
     */
    protected static $authenticationService;

    /**
     * Sets the authentication service.
     *
     * @param AuthenticationService $authenticationService
     */
    public static function setAuthenticationService(AuthenticationService $authenticationService): void
    {
        static::$authenticationService = $authenticationService;
    }

    /**
     * Initializes the configuration based on current TYPO3 mode (BE/FE) and
     * returns it afterwards.
     *
     * @return array<string, mixed> The corresponding configuration (BE/FE)
     */
    public static function initializeConfiguration()
    {
        if (Configuration::getMode() === 'be') {
            static::$config = Configuration::getBackendConfiguration();
        } else {
            static::$config = Configuration::getFrontendConfiguration();
        }
        return static::$config;
    }

    /**
     * Authenticates using LDAP and returns a user record or false
     * if operation fails.
     *
     * @param string $username
     * @param string|null $password
     * @param string|null $domain
     * @return bool|array<string, mixed> true or array of user info on success, otherwise false
     * @throws \Causal\IgLdapSsoAuth\Exception\UnresolvedPhpDependencyException when LDAP extension for PHP is not available
     */
    public static function ldapAuthenticate(
        string $username,
        #[\SensitiveParameter]
        ?string $password = null,
        ?string $domain = null
    ) {
        static::$lastAuthenticationDiagnostic = '';

        if ($username && Configuration::getValue('forceLowerCaseUsername')) {
            // Possible enhancement: use \TYPO3\CMS\Core\Charset\CharsetConverter::conv_case instead
            $username = strtolower($username);
        }

        $ldapInstance = Ldap::getInstance();

        // Valid user only if username and connect to LDAP server.
        if ($username && $ldapInstance->connect(Configuration::getLdapConfiguration())) {
            // Set extension configuration from TYPO3 mode (BE/FE).
            static::initializeConfiguration();

            $numberOfConfigurationRecords = count(
                GeneralUtility::makeInstance(ConfigurationRepository::class)
                ->findAll()
            );
            if (!empty($domain) && $numberOfConfigurationRecords > 1) {
                // Domain is set, so check it
                if (str_contains($domain, '.')) {
                    $domain = 'DC=' . implode(',DC=', explode('.', $domain));
                }
                $domain = strtolower($domain);

                $configDomain = strtolower(static::$config['users']['basedn']);
                $dcPosition = strpos($configDomain, 'dc');
                if ($dcPosition === false) {
                    return false;
                }
                $configDomain = substr($configDomain, $dcPosition);

                if ($domain !== $configDomain) {
                    // Domain does not match, stop validating here
                    static::getLogger()->notice(sprintf('User domain "%s" mismatches configuration domain "%s"', $domain, $configDomain));
                    return false;
                }
            }

            // Valid user from LDAP server
            if ($userdn = $ldapInstance->validateUser($username, $password, static::$config['users']['basedn'], static::$config['users']['filter'])) {
                static::getLogger()->info(sprintf('Successfully authenticated' . ($password === null ? ' SSO' : '') . ' user "%s" with LDAP', $username));

                if ($userdn === true) {
                    return true;
                }
                return static::synchroniseUser($userdn, $username);
            }
            static::$lastAuthenticationDiagnostic = $ldapInstance->getLastBindDiagnostic();
            if (!empty(static::$lastAuthenticationDiagnostic)) {
                static::getLogger()->notice(static::$lastAuthenticationDiagnostic);
            }

            // LDAP authentication failed.
            $ldapInstance->disconnect();

            // This is a notice because it is fine to fall back to standard TYPO3 authentication
            static::getLogger()->notice(sprintf('Could not authenticate user "%s" with LDAP', $username));

            return false;
        }

        // Get diagnostic if authentication failed because host was not reachable
        static::$lastAuthenticationDiagnostic = $ldapInstance->getLastBindDiagnostic();
        // LDAP authentication failed.
        static::getLogger()->warning('Cannot connect to LDAP or username is empty', ['username' => $username]);
        $ldapInstance->disconnect();
        return false;
    }

    /**
     * Returns the last static::ldap_auth() diagnostic (may be empty).
     *
     * @return string
     */
    public static function getLastAuthenticationDiagnostic(): string
    {
        return static::$lastAuthenticationDiagnostic;
    }

    /**
     * Synchronizes a user.
     *
     * @param string $userdn
     * @param string|null $username
     * @return array<string, mixed>|false
     */
    public static function synchroniseUser(string $userdn, ?string $username = null)
    {
        // User is valid. Get it from DN.
        $ldapUser = static::getLdapUser($userdn);

        if ($ldapUser === null) {
            return false;
        }

        if (!$username) {
            $userAttribute = Configuration::getUsernameAttribute(static::$config['users']['filter']);
            $username = $ldapUser[$userAttribute][0];
        }
        // Get user pid from user mapping.
        $typo3_users_pid = Configuration::getPid(static::$config['users']['mapping']);

        // Get TYPO3 user from username, DN and pid.
        $typo3_user = static::getTypo3User($username, $userdn, $typo3_users_pid);
        if ($typo3_user === null) {
            // Non-existing local users are not allowed to authenticate
            return false;
        }

        // Get LDAP and TYPO3 user groups for user
        ['typo3Groups' => $typo3_groups, 'ldapGroups' => $ldapGroups] = static::resolveUserGroups($ldapUser);
        if ($typo3_groups === null) {
            // Required LDAP groups are missing
            static::$lastAuthenticationDiagnostic = 'Missing required LDAP groups.';
            return false;
        }

        if (Configuration::getValue('IfUserExist') && empty($typo3_user['uid'])) {
            return false;
            // User does not exist in TYPO3.
        }
        if (empty($typo3_user['uid']) && (!empty($typo3_groups) || !Configuration::getValue('DeleteUserIfNoTYPO3Groups'))) {
            // Insert new user: use TCA configuration to override default values
            $userTable = static::$authenticationService->authInfo['db_user']['table'];
            if (is_array($GLOBALS['TCA'][$userTable]['columns'])) {
                foreach ($GLOBALS['TCA'][$userTable]['columns'] as $column => $columnConfig) {
                    if (isset($columnConfig['config']['default'])) {
                        $defaultValue = $columnConfig['config']['default'];
                        $typo3_user[$column] = $defaultValue;
                    } elseif ($columnConfig['config']['type'] === 'group') {
                        $typo3_user[$column] = '';
                    }
                }
            }

            $typo3_user['username'] = Typo3UserRepository::setUsername($typo3_user['username']);

            $typo3_user = Typo3UserRepository::add($userTable, $typo3_user);
        }

        if (!empty($typo3_user['uid'])) {
            // Let's restore deleted accounts since the only way to prevent an actual LDAP member
            // to authenticate is to set a "stop time" (endtime in DB) to the TYPO3 user record or
            // mark it as "disable"
            $typo3_user['deleted'] = 0;
            if ($typo3_user['endtime'] < $GLOBALS['EXEC_TIME']) {
                // Reset the stop time since we seem to want to restore a previously deleted account
                $typo3_user['endtime'] = 0;
            }

            $typo3_user['password'] = Typo3UserRepository::setRandomPassword();

            if ((empty($typo3_groups) && Configuration::getValue('DeleteUserIfNoTYPO3Groups'))) {
                $typo3_user['deleted'] = 1;
                $typo3_user['endtime'] = $GLOBALS['EXEC_TIME'];
                static::getLogger()->debug('User record has been deleted because she has no associated TYPO3 groups.', $typo3_user);
            }
            // Delete user if no LDAP groups found. The directory must have answered with an empty
            // result: if the search itself failed, the user is kept to be safe (e.g., temporary error)
            if (Configuration::getValue('DeleteUserIfNoLDAPGroups') && ($ldapGroups['count'] ?? null) === 0) {
                $typo3_user['deleted'] = 1;
                $typo3_user['endtime'] = $GLOBALS['EXEC_TIME'];
                static::getLogger()->debug('User record has been deleted because she has no LDAP groups.', $typo3_user);
            }
            // Set groups to user.
            $groupTable = static::getGroupTable();
            $typo3_user = Typo3UserRepository::setUserGroups($typo3_user, $typo3_groups, $groupTable);
            // Merge LDAP user with TYPO3 user from mapping.
            if ($typo3_user) {
                $typo3_user = static::merge($ldapUser, $typo3_user, static::$config['users']['mapping']);

                if (Configuration::getValue('forceLowerCaseUsername')) {
                    // Possible enhancement: use \TYPO3\CMS\Core\Charset\CharsetConverter::conv_case instead
                    $typo3_user['username'] = strtolower($typo3_user['username']);
                }

                // Update TYPO3 user.
                Typo3UserRepository::update(static::$authenticationService->authInfo['db_user']['table'], $typo3_user);

                $typo3_user['tx_igldapssoauth_from'] = 'LDAP';

                if ((bool)$typo3_user['deleted']
                    || ($typo3_user['starttime'] > 0 && $typo3_user['starttime'] > $GLOBALS['EXEC_TIME'])
                    || ($typo3_user['endtime'] > 0 && $typo3_user['endtime'] <= $GLOBALS['EXEC_TIME'])) {
                    // User has been updated in TYPO3, but it should not be granted to get an actual session
                    $typo3_user = false;
                }
            }
        } else {
            $typo3_user = false;
        }
        return $typo3_user;
    }

    /**
     * Returns an LDAP user.
     *
     * @param string|null $dn
     * @return array<int|string, mixed>
     */
    protected static function getLdapUser(?string $dn = null): ?array
    {
        // Restricting the list of returned attributes sometimes makes the
        // ldap_search() method issue a PHP warning:
        //     Warning: ldap_search(): Array initialization wrong
        // Therefore we leave the attributes array empty and expect the default
        // set if the extended mapping hook is used
        if (Configuration::hasExtendedMapping(static::$config['users']['mapping']) === true) {
            $attributes = [];
        } else {
            $attributes = Configuration::getLdapAttributes(static::$config['users']['mapping']);
            if (str_contains(static::$config['groups']['filter'], '{USERUID}')) {
                $attributes[] = 'uid';
            }
            if (!empty(static::$config['includePrimaryGroup'])) {
                // RFC 2307 and Active Directory
                array_push($attributes, 'gidnumber', 'primarygroupid', 'objectsid');
            }
            $attributes = array_values(array_unique($attributes));
        }

        $ldapInstance = Ldap::getInstance();
        $ldapInstance->connect(Configuration::getLdapConfiguration());

        $users = $ldapInstance->search(
            $dn,
            str_replace('{USERNAME}', '*', static::$config['users']['filter']),
            $attributes
        );

        $user = is_array($users[0]) ? $users[0] : null;

        $ldapInstance->disconnect();
        static::getLogger()->debug(sprintf('Retrieving LDAP user from DN "%s"', $dn), $user ?: []);

        return $user;
    }

    /**
     * Gets the TYPO3 user groups for a given LDAP user.
     *
     * @param array<string, mixed> $ldapUser LDAP user data
     * @param array<string, mixed>|null $configuration LDAP configuration
     * @param string $groupTable Name of the group table (should normally be either "be_groups" or "fe_groups")
     * @return array<array<string, mixed>>|null Array of groups or null if required LDAP groups are missing
     * @throws \Causal\IgLdapSsoAuth\Exception\InvalidUserGroupTableException
     */
    public static function getUserGroups(array $ldapUser, ?array $configuration = null, string $groupTable = ''): ?array
    {
        return static::resolveUserGroups($ldapUser, $configuration, $groupTable)['typo3Groups'];
    }

    /**
     * Gets the LDAP and TYPO3 user groups for a given LDAP user.
     *
     * @param array<string, mixed> $ldapUser LDAP user data
     * @param array<string, mixed>|null $configuration LDAP configuration
     * @param string $groupTable Name of the group table (should normally be either "be_groups" or "fe_groups")
     * @return array{typo3Groups: array<array<string, mixed>>|null, ldapGroups: array<int|string, mixed>}
     *         The TYPO3 groups (null if required LDAP groups are missing) and the LDAP groups as returned
     *         from the directory (including their "count")
     * @throws \Causal\IgLdapSsoAuth\Exception\InvalidUserGroupTableException
     */
    protected static function resolveUserGroups(array $ldapUser, ?array $configuration = null, string $groupTable = ''): array
    {
        if ($configuration === null) {
            $configuration = static::$config;
        }
        if (empty($groupTable)) {
            $groupTable = static::getGroupTable();
        }

        // User is valid only if exist in TYPO3.
        // Get LDAP groups from LDAP user.
        $typo3_groups = [];
        $allLdapGroups = static::getLdapGroups($ldapUser);
        $ldapGroups = $allLdapGroups;
        unset($ldapGroups['count']);

        /** @var \Causal\IgLdapSsoAuth\Domain\Model\BackendUserGroup[]|\Causal\IgLdapSsoAuth\Domain\Model\FrontendUserGroup[] $requiredLDAPGroups */
        $requiredLDAPGroups = Configuration::getValue('requiredLDAPGroups');

        if (empty($ldapGroups)) {
            if (!empty($requiredLDAPGroups)) {
                return ['typo3Groups' => null, 'ldapGroups' => $allLdapGroups];
            }
        } else {
            // Get pid from group mapping
            $typo3GroupPid = Configuration::getPid($configuration['groups']['mapping']);

            // Several LDAP entries (e.g., aliases) may stand for the very same group
            $ldapGroups = static::removeDuplicateLdapGroups(
                $ldapGroups,
                $configuration['groups']['mapping'],
                (int)$typo3GroupPid
            );

            $typo3GroupsTemp = static::getTypo3Groups(
                $ldapGroups,
                $groupTable,
                $typo3GroupPid,
                $configuration['groups']['mapping']
            );

            if (!empty($requiredLDAPGroups)) {
                $hasRequired = false;
                $groupUids = [];
                foreach ($typo3GroupsTemp as $typo3Group) {
                    $groupUids[] = $typo3Group['uid'] ?? 0; // 0 happens for groups to be created
                }
                foreach ($requiredLDAPGroups as $group) {
                    if (in_array($group->getUid(), $groupUids)) {
                        $hasRequired = true;
                        break;
                    }
                }
                if (!$hasRequired) {
                    return ['typo3Groups' => null, 'ldapGroups' => $allLdapGroups];
                }
            }

            if (Configuration::getValue('IfGroupExist') && empty($typo3GroupsTemp)) {
                return ['typo3Groups' => [], 'ldapGroups' => $allLdapGroups];
            }

            $i = 0;
            foreach ($typo3GroupsTemp as $typo3Group) {
                if (Configuration::getValue('GroupsNotSynchronize') && empty($typo3Group['uid'])) {
                    // Groups should not get synchronized and the current group is invalid
                    continue;
                }
                if (Configuration::getValue('GroupsNotSynchronize')) {
                    $typo3_groups[] = $typo3Group;
                } elseif (empty($typo3Group['uid'])) {
                    $newGroup = Typo3GroupRepository::add(
                        $groupTable,
                        $typo3Group
                    );

                    $typo3_group_merged = static::merge(
                        $ldapGroups[$i],
                        $newGroup,
                        $configuration['groups']['mapping']
                    );

                    Typo3GroupRepository::update(
                        $groupTable,
                        $typo3_group_merged
                    );

                    $typo3Group = Typo3GroupRepository::fetch(
                        $groupTable,
                        $typo3_group_merged['uid']
                    );
                    $typo3_groups[] = $typo3Group[0];
                } else {
                    // Restore group that may have been previously deleted
                    $typo3Group['deleted'] = 0;
                    $typo3_group_merged = static::merge(
                        $ldapGroups[$i],
                        $typo3Group,
                        $configuration['groups']['mapping']
                    );

                    Typo3GroupRepository::update(
                        $groupTable,
                        $typo3_group_merged
                    );

                    $typo3Group = Typo3GroupRepository::fetch(
                        $groupTable,
                        $typo3_group_merged['uid']
                    );
                    $typo3_groups[] = $typo3Group[0];
                }

                $i++;
            }
        }

        $event = NotificationUtility::dispatch(new AfterComputeUserGroupsEvent(
            $ldapUser,
            $configuration,
            $groupTable,
            $typo3_groups
        ));
        $typo3_groups = $event->getTypo3Groups();

        // Hook for processing the groups
        if (is_array($GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['ig_ldap_sso_auth']['getGroupsProcessing'] ?? null)) {
            foreach ($GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['ig_ldap_sso_auth']['getGroupsProcessing'] as $className) {
                trigger_error(
                    'Hook getGroupsProcessing is deprecated since version 4.1. Please migrate '
                    . $className . ' to listen to the PSR-14 event "AfterComputeUserGroupsEvent".',
                    E_USER_DEPRECATED
                );

                /** @var class-string<\Causal\IgLdapSsoAuth\Utility\GetGroupsProcessorInterface> $className */
                /** @var \Causal\IgLdapSsoAuth\Utility\GetGroupsProcessorInterface $postProcessor */
                $postProcessor = GeneralUtility::makeInstance($className);
                if ($postProcessor instanceof \Causal\IgLdapSsoAuth\Utility\GetGroupsProcessorInterface) {
                    $postProcessor->getUserGroups($groupTable, $ldapUser, $typo3_groups);
                } else {
                    throw new \RuntimeException('Processor ' . get_class($postProcessor) . ' must implement the \\Causal\\IgLdapSsoAuth\\Utility\\GetGroupsProcessorInterface interface', 1431340191);
                }
            }
        }
        return ['typo3Groups' => $typo3_groups, 'ldapGroups' => $allLdapGroups];
    }

    /**
     * Returns LDAP groups associated to a given user.
     *
     * @param array<string, mixed> $ldapUser
     * @return array<int|string, mixed>
     */
    protected static function getLdapGroups(array $ldapUser = []): array
    {
        // Make sure configuration is properly initialized, there could be a change of context
        // (Backend/Frontend) between calls
        static::initializeConfiguration();

        // Get groups attributes from group mapping configuration.
        $ldapGroupAttributes = Configuration::getLdapAttributes(static::$config['groups']['mapping']);
        $ldapGroups = ['count' => 0];

        $ldapConfiguration = Configuration::getLdapConfiguration();
        $instanceIdentifier = md5(serialize($ldapConfiguration));
        $ldapInstance = Ldap::getInstance($instanceIdentifier);
        if (!$ldapInstance->isConnected()) {
            $ldapInstance->connect($ldapConfiguration);
        }

        if (Configuration::getValue('evaluateGroupsFromMembership')) {
            // Get LDAP groups from membership attribute
            if ($membership = LdapGroup::getMembership($ldapUser, static::$config['users']['mapping'])) {
                $ldapGroups = LdapGroup::selectFromMembership(
                    static::$config['groups']['basedn'],
                    static::$config['groups']['filter'],
                    $membership,
                    $ldapGroupAttributes,
                    // If groups should not get synchronized, there is no need to actively check them
                    // against the LDAP server, simply accept every groups from $membership matching
                    // the baseDN for groups, because LDAP groups not existing locally will simply be
                    // skipped and not automatically created. This allows groups to be available on a
                    // different LDAP server (see https://forge.typo3.org/issues/64141):
                    !(bool)static::$config['GroupsNotSynchronize'],
                    $ldapInstance
                );
            }
        } else {
            // Get LDAP groups from DN of user.
            $ldapGroups = LdapGroup::selectFromUser(
                static::$config['groups']['basedn'],
                static::$config['groups']['filter'],
                $ldapUser['dn'],
                !empty($ldapUser['uid'][0]) ? $ldapUser['uid'][0] : '',
                $ldapGroupAttributes,
                $ldapInstance
            );
        }

        if (!empty(static::$config['includePrimaryGroup'])) {
            $primaryGroups = LdapGroup::selectPrimaryGroup(
                static::$config['groups']['basedn'],
                $ldapUser,
                $ldapGroupAttributes,
                $ldapInstance
            );
            foreach ($primaryGroups as $key => $primaryGroup) {
                if (!is_int($key) || static::isLdapGroupListed($ldapGroups, $primaryGroup['dn'] ?? '')) {
                    continue;
                }
                $ldapGroups[] = $primaryGroup;
                $ldapGroups['count'] = ($ldapGroups['count'] ?? 0) + 1;
            }
        }

        static::getLogger()->debug(sprintf('Retrieving LDAP groups for user "%s"', $ldapUser['dn']), $ldapGroups);

        return $ldapGroups;
    }

    /**
     * @param array<int|string, mixed> $ldapGroups
     */
    protected static function isLdapGroupListed(array $ldapGroups, string $dn): bool
    {
        foreach ($ldapGroups as $key => $ldapGroup) {
            if (is_int($key) && strcasecmp((string)($ldapGroup['dn'] ?? ''), $dn) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns a TYPO3 user.
     *
     * @param string $username
     * @param string $userDn
     * @param int|null $pid
     * @return array<string, mixed>|null
     */
    protected static function getTypo3User(string $username, string $userDn, ?int $pid = null): ?array
    {
        $user = null;

        $typo3_users = Typo3UserRepository::fetch(static::$authenticationService->authInfo['db_user']['table'], 0, $pid, $username, $userDn);
        if ($typo3_users) {
            // Check option "Users that are not already present in TYPO3 may not log on"
            // Note: there is no need to manually remove users with inactive starttime/endtime since
            //       this is catched by TYPO3 anyway
            if (Configuration::getValue('IfUserExist')) {
                // Ensure every returned record is active
                $numberOfUsers = count($typo3_users);
                for ($i = 0; $i < $numberOfUsers; $i++) {
                    if (!empty($typo3_users[$i]['deleted'])) {
                        // User is deleted => behave as if it did not exist at all!
                        // Note: if user is inactive (disable=1), this will be catched by TYPO3 automatically
                        //       but we need to manually remove it here otherwise this extension would silently
                        //       restore the deleted user (which is a design choice)
                        unset($typo3_users[$i]);
                    }
                }

                // Reset the array's indices
                $typo3_users = array_values($typo3_users);
            }

            // We want to return only first user in any case, if more than one are returned (e.g.,
            // same username/DN twice) actual authentication will fail anyway later on
            $user = is_array($typo3_users[0] ?? null) ? $typo3_users[0] : null;
        } elseif (!Configuration::getValue('IfUserExist')) {
            $user = Typo3UserRepository::create(static::$authenticationService->authInfo['db_user']['table']);

            $user['pid'] = (int)$pid;
            $user['crdate'] = $GLOBALS['EXEC_TIME'];
            $user['tstamp'] = $GLOBALS['EXEC_TIME'];
            $user['username'] = $username;
            $user['tx_igldapssoauth_dn'] = $userDn;
        }

        return $user;
    }

    /**
     * Returns TYPO3 groups associated to $ldapGroups or create
     * fresh records if they don't exist yet.
     *
     * @param array<array<string, mixed>> $ldapGroups
     * @param string|null $table
     * @param int|null $pid
     * @param array<string, mixed> $mapping
     * @return array<array<string, mixed>>
     */
    public static function getTypo3Groups(
        array $ldapGroups = [],
        ?string $table = null,
        ?int $pid = null,
        array $mapping = []
    ): array {
        if (empty($ldapGroups)) {
            // Early return
            return [];
        }

        $typo3Groups = [];

        foreach ($ldapGroups as $ldapGroup) {
            $groupName = null;
            if (isset($mapping['title']) &&  preg_match('`<([^$]*)>`', $mapping['title'])) {
                $groupName = static::replaceLdapMarkers($mapping['title'], $ldapGroup);
            }
            $existingTypo3Groups = Typo3GroupRepository::fetch($table, 0, $pid, static::getMappedGroupDn($ldapGroup, $mapping, (int)$pid), $groupName);

            if (!empty($existingTypo3Groups)) {
                $typo3Group = $existingTypo3Groups[0];
            } else {
                $typo3Group = Typo3GroupRepository::create($table);
                $typo3Group['pid'] = (int)$pid;
                $typo3Group['crdate'] = $GLOBALS['EXEC_TIME'];
                $typo3Group['tstamp'] = $GLOBALS['EXEC_TIME'];
            }

            $typo3Groups[] = $typo3Group;
        }

        return $typo3Groups;
    }

    /**
     * Removes the LDAP groups corresponding to a TYPO3 group which is already
     * represented by a previous LDAP group.
     *
     * Different LDAP entries may identify the same group once mapped, e.g., when
     * group membership is expressed with aliases (one per member, or several for
     * a same member) and the DN of the actual group is extracted from their DN.
     *
     * @param array<array<string, mixed>> $ldapGroups
     * @param array<string, mixed> $mapping Parsed mapping definition
     * @param int $pid
     * @return array<int, array<string, mixed>> Re-indexed list, in the same order
     */
    public static function removeDuplicateLdapGroups(array $ldapGroups, array $mapping, int $pid = 0): array
    {
        $uniqueGroups = [];
        $knownDns = [];
        foreach ($ldapGroups as $ldapGroup) {
            // The comparison of DNs is case-insensitive
            $dn = strtolower(static::getMappedGroupDn($ldapGroup, $mapping, $pid));
            if (isset($knownDns[$dn])) {
                continue;
            }
            $knownDns[$dn] = true;
            $uniqueGroups[] = $ldapGroup;
        }

        return $uniqueGroups;
    }

    /**
     * Returns the DN used to identify the TYPO3 group corresponding to an LDAP group,
     * as stored in field "tx_igldapssoauth_dn".
     *
     * It is the DN of the LDAP group unless the mapping alters it with TypoScript
     * (e.g., when group membership is expressed with aliases and the DN of the
     * actual group must be extracted from the DN of the alias). The mapping must be
     * applied before looking for an existing group, otherwise it would not be found.
     *
     * @param array<string, mixed> $ldapGroup
     * @param array<string, mixed> $mapping Parsed mapping definition
     * @param int $pid
     * @return string
     */
    public static function getMappedGroupDn(array $ldapGroup, array $mapping, int $pid): string
    {
        $dn = (string)$ldapGroup['dn'];
        if (!isset($mapping['tx_igldapssoauth_dn.'])) {
            return $dn;
        }

        $mappedGroup = static::merge(
            $ldapGroup,
            ['pid' => $pid, 'tx_igldapssoauth_dn' => ''],
            [
                'tx_igldapssoauth_dn' => '<dn>',
                'tx_igldapssoauth_dn.' => $mapping['tx_igldapssoauth_dn.'],
            ]
        );

        return (string)($mappedGroup['tx_igldapssoauth_dn'] ?? '') !== ''
            ? (string)$mappedGroup['tx_igldapssoauth_dn']
            : $dn;
    }

    /**
     * Returns TYPO3 users associated to $ldap_users or create fresh records
     * if they don't exist yet.
     *
     * @param array<array<string, mixed>> $ldapUsers
     * @param array<string, mixed> $mapping
     * @param string $table
     * @param int|null $pid
     * @return array<array<string, mixed>>
     */
    public static function getTypo3Users(
        array $ldapUsers = [],
        array $mapping = [],
        ?string $table = null,
        ?int $pid = null
    ): array {
        if (empty($ldapUsers)) {
            // Early return
            return [];
        }

        $typo3Users = [];

        foreach ($ldapUsers as $ldapUser) {
            $username = null;
            if (isset($mapping['username']) && preg_match('`<([^$]*)>`', $mapping['username'])) {
                $username = static::replaceLdapMarkers($mapping['username'], $ldapUser);
            }
            $existingTypo3Users = Typo3UserRepository::fetch($table, 0, $pid, $username, $ldapUser['dn']);

            if (!empty($existingTypo3Users)) {
                $typo3User = $existingTypo3Users[0];
            } else {
                $typo3User = Typo3UserRepository::create($table);
                $typo3User['pid'] = (int)$pid;
                $typo3User['crdate'] = $GLOBALS['EXEC_TIME'];
                $typo3User['tstamp'] = $GLOBALS['EXEC_TIME'];
            }

            $typo3Users[] = $typo3User;
        }

        return $typo3Users;
    }

    /**
     * Merges a user from LDAP and from TYPO3.
     *
     * @param array<string, mixed> $ldap
     * @param array<string, mixed> $typo3
     * @param array<string, mixed> $mapping Parsed mapping definition
     * @param bool $reportErrors
     * @param string $disableField
     * @return array<string, mixed>
     * @see \Causal\IgLdapSsoAuth\Library\Configuration::parseMapping()
     */
    public static function merge(
        array $ldap = [],
        array $typo3 = [],
        array $mapping = [],
        bool $reportErrors = false,
        string $disableField = ''
    ): array {
        $out = $typo3;
        $typoScriptKeys = [];

        // Process every field (except "usergroup" and "parentGroup") which is not a TypoScript definition
        foreach ($mapping as $field => $value) {
            if (!str_ends_with($field, '.')) {
                if ($field !== 'usergroup' && $field !== 'parentGroup') {
                    try {
                        $out = static::mergeSimple($ldap, $out, $field, (string)$value);
                        if ($field === $disableField) {
                            $out['__' . $disableField] = $out[$disableField];
                        }
                    } catch (\UnexpectedValueException $uve) {
                        if ($reportErrors) {
                            $out['__errors'][] = $uve->getMessage();
                        }
                    }
                }
            } else {
                $typoScriptKeys[] = $field;
            }
        }

        if (!empty($typoScriptKeys)) {
            $flattenedLdap = [];
            foreach ($ldap as $key => $value) {
                if (!is_numeric($key)) {
                    if (is_array($value)) {
                        unset($value['count']);
                        $value = implode(LF, $value);
                    }
                    $flattenedLdap[$key] = $value;
                }
            }

            $typo3Version = (new Typo3Version())->getMajorVersion();
            $backupTSFE = $GLOBALS['TSFE'] ?? null;
            $replacedTSFE = false;
            if ($typo3Version < 13) {
                $replacedTSFE = true;

                // Advanced stdWrap methods require a valid $GLOBALS['TSFE'] => create the most lightweight one
                $pageId = (int)$typo3['pid'];
                // Use SiteFinder to get a Site object for the current page tree
                $siteFinder = GeneralUtility::makeInstance(\TYPO3\CMS\Core\Site\SiteFinder::class);
                try {
                    $currentSite = $siteFinder->getSiteByPageId($pageId);
                } catch (SiteNotFoundException $e) {
                    $allSites = $siteFinder->getAllSites();
                    $currentSite = reset($allSites);
                    $pageId = $currentSite->getRootPageId();
                }

                // Context is a singleton, so we can get the current Context by instantiation
                $currentContext = GeneralUtility::makeInstance(Context::class);

                $pageArguments = GeneralUtility::makeInstance(
                    PageArguments::class,
                    $pageId,
                    (string)PageRepository::DOKTYPE_SYSFOLDER,
                    []
                );
                $frontendUserAuthentication = GeneralUtility::makeInstance(FrontendUserAuthentication::class);

                // Use Site & Context to instantiate TSFE properly for TYPO3 v10+
                $GLOBALS['TSFE'] = GeneralUtility::makeInstance(
                    TypoScriptFrontendController::class,
                    $currentContext,
                    $currentSite,
                    $currentSite->getDefaultLanguage(),
                    $pageArguments,
                    $frontendUserAuthentication
                );
            }

            if ($typo3Version === 13 && !($GLOBALS['TSFE'] ?? null) instanceof TypoScriptFrontendController) {
                // TYPO3 v13: stdWrap "split" writes to $GLOBALS['TSFE']->register, which does not
                // exist outside of a frontend request (e.g., when logging in to the backend)
                $replacedTSFE = true;
                $GLOBALS['TSFE'] = GeneralUtility::makeInstance(TypoScriptFrontendController::class);
            }

            /** @var ContentObjectRenderer $contentObj */
            $contentObj = GeneralUtility::makeInstance(ContentObjectRenderer::class);
            if (($GLOBALS['TYPO3_REQUEST'] ?? null) instanceof ServerRequestInterface && method_exists($contentObj, 'setRequest')) {
                // TYPO3 v13+ requires a PSR-7 request for nested content objects (e.g., "split")
                $contentObj->setRequest($GLOBALS['TYPO3_REQUEST']);
            }
            $contentObj->start($flattenedLdap, '');

            // Process every TypoScript definition
            foreach ($typoScriptKeys as $typoScriptKey) {
                // Remove the trailing period to get corresponding field name
                $field = substr($typoScriptKey, 0, -1);
                $value = $out[$field] ?? '';
                $value = $contentObj->stdWrap($value, $mapping[$typoScriptKey]);
                $out = static::mergeSimple([$field => $value], $out, $field, $value);
                if ($field === $disableField) {
                    $out['__' . $disableField] = $out[$disableField];
                }
            }

            if ($replacedTSFE) {
                $GLOBALS['TSFE'] = $backupTSFE;
            }
        }

        return $out;
    }

    /**
     * Merges a field from LDAP into a TYPO3 record.
     *
     * @param array<string, mixed> $ldap
     * @param array<string, mixed> $typo3
     * @param string $field
     * @param string $value
     * @return array<string, mixed> Modified $typo3 array
     * @throws \UnexpectedValueException
     */
    protected static function mergeSimple(array $ldap, array $typo3, string $field, string $value): array
    {
        // Standard marker or custom function
        if (preg_match('`{([^$]*)}`', $value, $matches)) {
            switch ($value) {
                case '{DATE}':
                    $mappedValue = $GLOBALS['EXEC_TIME'];
                    break;
                case '{RAND}':
                    $mappedValue = rand();
                    break;
                default:
                    $mappedValue = '';
                    $parameters = explode(';', $matches[1]);
                    $hookParameters = [];

                    foreach ($parameters as $parameter) {
                        [$parameterKey, $parameterValue] = explode('|', $parameter, 2);
                        $hookParameters[trim($parameterKey)] = $parameterValue;
                    }
                    if (empty($hookParameters['hookName'])) {
                        throw new \UnexpectedValueException(sprintf('Custom marker hook parameter "hookName" is undefined: %s', $matches[0]), 1430138379);
                    }
                    $hookName = $hookParameters['hookName'];
                    $ldapAttributes = Configuration::getLdapAttributes([$value]);
                    // hook for processing user information once inserted or updated in the database
                    if (is_array($GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['ig_ldap_sso_auth']['extraMergeField']) &&
                        !empty($GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['ig_ldap_sso_auth']['extraMergeField'][$hookName])
                    ) {

                        /** @var class-string $hookClassName */
                        $hookClassName = $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['ig_ldap_sso_auth']['extraMergeField'][$hookName];
                        $_procObj = GeneralUtility::makeInstance($hookClassName);
                        if (!is_callable([$_procObj, 'extraMerge'])) {
                            throw new \UnexpectedValueException(sprintf('Custom marker hook "%s" does not have a method "extraMerge"', $hookName), 1430140817);
                        }
                        $mappedValue = $_procObj->extraMerge($field, $typo3, $ldap, $ldapAttributes, $hookParameters);
                    }
                    break;
            }

            // LDAP attribute
        } elseif (preg_match('`<([^$]*)>`', $value, $attribute)) {
            if ($field === 'tx_igldapssoauth_dn' || ($field === 'title' && $value === '<dn>')) {
                $mappedValue = $ldap[strtolower($attribute[1])];
            } else {
                $mappedValue = static::replaceLdapMarkers($value, $ldap);
            }

            // Constant
        } else {
            $mappedValue = $value;
        }

        // If field exists in TYPO3, set it to the mapped value
        if (array_key_exists($field, $typo3)) {
            $typo3[$field] = $mappedValue;

            // Otherwise, it is some extra value, which we store in a special sub-array
            // This may be data that is meant to be mapped onto other database tables
        } else {
            if (!isset($typo3['__extraData'])) {
                $typo3['__extraData'] = [];
            }
            $typo3['__extraData'][$field] = $mappedValue;
        }

        return $typo3;
    }

    /**
     * Replaces all LDAP markers (e.g. <cn>) with their corresponding values
     * in the LDAP data array.
     *
     * If no matching value was found in the array the marker will be removed.
     *
     * @param string $markerString The string containing the markers that should be replaced
     * @param array<string, mixed> $ldapData Array containing the LDAP data that should be used for replacement
     * @return string The string with the replaced / removed markers
     */
    public static function replaceLdapMarkers(string $markerString, array $ldapData): string
    {
        preg_match_all('/<(.+?)>/', $markerString, $matches);

        foreach ($matches[0] as $index => $fullMatchedMarker) {
            $ldapProperty = strtolower($matches[1][$index]);

            if (isset($ldapData[$ldapProperty])) {
                $ldapValue = $ldapData[$ldapProperty];
                if (is_array($ldapValue)) {
                    $ldapValue = $ldapValue[0];
                }
                $markerString = str_replace($fullMatchedMarker, $ldapValue, $markerString);
            } else {
                $markerString = str_replace($fullMatchedMarker, '', $markerString);
            }
        }

        return $markerString;
    }

    /**
     * Returns an array of RDNs from a given DN.
     *
     * @param string $dn
     * @param int $limit
     * @return array<int, string>
     */
    public static function getRelativeDistinguishedNames(string $dn, ?int $limit = null): array
    {
        // We want to extract RDNs by splitting on comma, but we
        // make sure that any escaped comma (\,) will NOT be taken
        // into account thanks to a look-behind assertion in pattern
        $pattern = '#(?<!\\\\),#';

        $parts = $limit === null
            ? preg_split($pattern, $dn)
            : preg_split($pattern, $dn, $limit);

        return $parts;
    }

    /**
     * @return string
     */
    protected static function getGroupTable(): string
    {
        if (isset(static::$authenticationService) && !empty(static::$authenticationService->authInfo['db_groups']['table'])) {
            $groupTable = static::$authenticationService->authInfo['db_groups']['table'];
        } else {
            if (CompatUtility::getTypo3Mode(static::$authenticationService->authInfo['loginType']) === 'BE') {
                $groupTable = 'be_groups';
            } else {
                $groupTable = 'fe_groups';
            }
        }
        return $groupTable;
    }

    /**
     * Returns a logger.
     *
     * @return LoggerInterface
     */
    protected static function getLogger(): LoggerInterface
    {
        /** @var \TYPO3\CMS\Core\Log\Logger|null $logger */
        static $logger = null;

        if ($logger === null) {
            $logger = GeneralUtility::makeInstance(LogManager::class)->getLogger(__CLASS__);
        }

        return $logger;
    }
}
