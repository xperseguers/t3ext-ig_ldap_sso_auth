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
     * Returns the primary group of a user, which is not necessarily listed in the group membership:
     *
     * - Active Directory: the group whose objectSid is the one of the domain of the user followed
     *   by the "primaryGroupID" (the RID) of the user
     * - RFC 2307 (POSIX): the "posixGroup" having the "gidNumber" of the user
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

        if ($ldapInstance === null) {
            return $ldapGroups;
        }

        $sid = static::getPrimaryGroupSid($ldapUser);
        if ($sid !== null) {
            $filter = '(&(objectClass=group)(objectSid=' . static::escapeBinaryForFilter($sid) . '))';
        } else {
            $gidNumber = $ldapUser['gidnumber'][0] ?? '';
            // The attribute is optional (e.g., only set for some users)
            if (!is_scalar($gidNumber) || !ctype_digit((string)$gidNumber)) {
                return $ldapGroups;
            }
            $filter = '(&(objectClass=posixGroup)(gidNumber=' . $gidNumber . '))';
        }

        $groups = $ldapInstance->search($baseDn, $filter, $attributes);
        foreach ($groups as $key => $group) {
            if (is_int($key) && is_array($group)) {
                $ldapGroups[] = $group;
                $ldapGroups['count']++;
            }
        }

        return $ldapGroups;
    }

    /**
     * Returns the (binary) SID of the primary group of an Active Directory user, that is the SID
     * of the user where the last sub-authority (the RID of the user) is replaced by the
     * "primaryGroupID" of the user.
     *
     * Note: the binary value is only reliable when the character set of the LDAP server is
     * the one of TYPO3 (utf-8 for Active Directory), as no conversion should take place.
     *
     * @param array<int|string, mixed> $ldapUser
     * @return string|null null if the user has no (valid) "objectSid" and "primaryGroupID"
     */
    public static function getPrimaryGroupSid(array $ldapUser): ?string
    {
        $userSid = $ldapUser['objectsid'][0] ?? null;
        $rid = $ldapUser['primarygroupid'][0] ?? null;
        if (!is_string($userSid) || !is_scalar($rid) || !ctype_digit((string)$rid) || (int)$rid > 0xFFFFFFFF) {
            return null;
        }

        // Revision (1 byte), number of sub-authorities (1 byte), authority (6 bytes), sub-authorities (4 bytes each)
        $subAuthorities = ord($userSid[0] ?? "\0") === 1 ? ord($userSid[1] ?? "\0") : 0;
        if ($subAuthorities < 1 || strlen($userSid) !== 8 + 4 * $subAuthorities) {
            return null;
        }

        return substr($userSid, 0, -4) . pack('V', (int)$rid);
    }

    /**
     * Escapes every byte of a binary value for a search filter, as "\hh".
     */
    protected static function escapeBinaryForFilter(string $value): string
    {
        return '\\' . implode('\\', str_split(bin2hex($value), 2));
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
