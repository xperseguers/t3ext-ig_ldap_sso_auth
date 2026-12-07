.. _breaking-changes:

Breaking Changes
================

.. _breaking-changes-v430:

Version 4.3.0
-------------

- The frontend option "Purge Frontend users: Delete Frontend user upon login if
  no LDAP groups are found" (``TYPO3FEDeleteUserIfNoLDAPGroups``) now works as
  documented. Because of a bug it never deleted a user for whom the directory
  returned no group, whereas it did delete users when the search for groups
  itself failed (e.g., invalid base DN of the groups). Now a user is deleted
  upon login if, and only if, the LDAP server answers that she belongs to no
  group. If the search for groups fails, the user is kept.

  If you had enabled this option without noticing that it was not doing
  anything, review it **before upgrading**: users without any LDAP group will
  be marked as deleted when they log in.

.. _breaking-changes-v400:

Version 4.0.0
-------------

- Configuration option ``useExtConfConfiguration`` has been removed completely.
  This option was used to enable configuring LDAP settings via PHP code instead
  of a database record. In an attempt to streamline and be more consistent with
  internal types, this option has been removed. If you were using this option,
  you will need to migrate your custom code to use the PSR-14 event
  `ConfigurationLoadedEvent <https://github.com/xperseguers/t3ext-ig_ldap_sso_auth/blob/master/Classes/Event/CustomConfigurationEvent.php>`__
  instead.
