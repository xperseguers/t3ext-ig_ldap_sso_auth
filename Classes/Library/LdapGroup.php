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

/**
 * Class tx_igldapssoauth_typo3_group for the 'ig_ldap_sso_auth' extension.
 *
 * @author     Michael Gagnon <mgagnon@infoglobe.ca>
 */
class LdapGroup
{
    /**
     * Returns LDAP group records based on a list of DNs provided as $membership,
     * taking group's baseDN and filter into consideration.
     *
     * @param string $baseDn
     * @param string $filter
     * @param array<int|string, string> $membership
     * @param array<int, string> $attributes
     * @param bool $extendedCheck true if groups should be actively checked against LDAP server, false to check against baseDN solely
     * @param Ldap|null $ldapInstance
     * @return array<int|string, mixed>
     */
    public static function selectFromMembership(
        string $baseDn,
        string $filter,
        array $membership = [],
        array $attributes = [],
        bool $extendedCheck = true,
        ?Ldap $ldapInstance = null
    ) {
        $ldapGroups['count'] = 0;

        if (empty($membership) || empty($filter) || $ldapInstance === null) {
            return $ldapGroups;
        }

        unset($membership['count']);

        foreach ($membership as $groupDn) {
            if (!empty($baseDn) && strcasecmp(substr($groupDn, -strlen($baseDn)), $baseDn) !== 0) {
                // Group $groupDn does not match the required baseDn for LDAP groups
                continue;
            }
            if ($extendedCheck) {
                $ldapGroup = $ldapInstance->search($groupDn, $filter, $attributes);
            } else {
                $parts = explode(',', $groupDn);
                [$firstAttribute, $value] = explode('=', $parts[0]);
                $firstAttribute = strtolower($firstAttribute);
                $ldapGroup = [
                    0 => [
                        0 => $firstAttribute,
                        $firstAttribute => [
                            0 => $value,
                            'count' => 1,
                        ],
                        'dn' => $groupDn,
                        'count' => 1,
                    ],
                    'count' => 1,
                ];
            }
            if (!isset($ldapGroup['count']) || $ldapGroup['count'] == 0) {
                continue;
            }
            $ldapGroups['count']++;
            $ldapGroups[] = $ldapGroup[0];
        }

        return $ldapGroups;
    }

    /**
     * Returns groups associated to a given user (identified either by his DN or his uid attribute).
     *
     * @param string $baseDn
     * @param string $filter
     * @param string $userDn
     * @param string $userUid
     * @param array<int, string> $attributes
     * @param Ldap|null $ldapInstance
     * @return array<int|string, mixed>
     */
    public static function selectFromUser(
        string $baseDn,
        string $filter = '',
        string $userDn = '',
        string $userUid = '',
        array $attributes = [],
        ?Ldap $ldapInstance = null
    ) {
        if ($ldapInstance === null) {
            return [];
        }

        $filter = str_replace('{USERDN}', $ldapInstance->escapeDnForFilter($userDn), $filter);
        $filter = str_replace('{USERUID}', $ldapInstance->escapeDnForFilter($userUid), $filter);

        // A user may be member of more groups than the number of entries of a page
        return $ldapInstance->searchAll($baseDn, $filter, $attributes);
    }

    /**
     * Returns the group(s) having the given gidNumber (RFC 2307 "posixGroup"), that is
     * the primary group of a user, which is not necessarily listed in the group membership.
     *
     * @param string $baseDn
     * @param array<int|string, mixed> $ldapUser
     * @param array<int, string> $attributes
     * @param Ldap|null $ldapInstance
     * @return array<int|string, mixed>
     */
    public static function selectPrimaryGroup(
        string $baseDn,
        array $ldapUser = [],
        array $attributes = [],
        ?Ldap $ldapInstance = null
    ): array {
        $ldapGroups = ['count' => 0];

        $gidNumber = $ldapUser['gidnumber'][0] ?? '';
        // The attribute is optional (e.g., not part of Active Directory, or only set for some users)
        if ($ldapInstance === null || !is_scalar($gidNumber) || !ctype_digit((string)$gidNumber)) {
            return $ldapGroups;
        }

        $groups = $ldapInstance->search($baseDn, '(&(objectClass=posixGroup)(gidNumber=' . $gidNumber . '))', $attributes);
        foreach ($groups as $key => $group) {
            if (is_int($key) && is_array($group)) {
                $ldapGroups[] = $group;
                $ldapGroups['count']++;
            }
        }

        return $ldapGroups;
    }

    /**
     * Returns the membership information for a given user.
     *
     * @param array<string, mixed> $ldapUser
     * @param array<string, mixed> $mapping
     * @return array<int|string, string>|bool
     */
    public static function getMembership(array $ldapUser = [], array $mapping = [])
    {
        if (
            isset($mapping['usergroup'])
            && preg_match('`<([^$]*)>`', $mapping['usergroup'], $attribute)
            && array_key_exists(strtolower($attribute[1]), $ldapUser)
        ) {
            return $ldapUser[strtolower($attribute[1])];
        }

        return false;
    }
}
