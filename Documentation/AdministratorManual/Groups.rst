.. _admin-manual-fegroups:
.. _admin-manual-begroups:

FE_GROUPS and BE_GROUPS
-----------------------

The fourth and sixth tabs can be filled exactly the same way. The only
difference between them is that FE_GROUPS stores the configurations for the
frontend LDAP user group association and BE_GROUPS stores the configurations for
the backend LDAP user group association.

You may only fill the sections you need; that is, FE_GROUPS if you need frontend
authentication and BE_GROUPS if you need backend authentication.

You should skip this entire section if you just want to validate the
authentication and do not want to use any groups coming from LDAP.

.. only:: html

	**Sections:**

	.. toctree::
		:local:
		:depth: 1


.. _admin-manual-fegroups-basedn:
.. _admin-manual-begroups-basedn:

Base DN
^^^^^^^

Full DN path of the directory containing all the groups that are related to your
LDAP users and you want to use in your TYPO3 website.

**Example:**

::

	ou=groups,dc=example,dc=com

.. caution::

	Be sure you do **not** include any blank space between the :term:`DN`'s
	arguments, e.g., ::

		ou=groups, dc=example, dc=com

	because this will break the membership since LDAP servers are returning a
	:term:`DN` without any blank space and this extension is doing a simple
	string comparison as a security measure.


.. _admin-manual-fegroups-filter:
.. _admin-manual-begroups-filter:

Filter
^^^^^^

Filter to be used to add restrictions that allow you to exclude objects from
specific properties. The syntax used in this field is the standard LDAP search
syntax.

This field should not be left empty although it is not marked as required. Be
sure to always double-check your configuration using the wizard in the backend
module.

**Example:**

::

	(objectClass=posixGroup)

.. note::

	The string ``{USERDN}`` will be substituted by the Distinguished Name (DN) of
	the authenticated user, the string ``{USERUID}`` will be substituted by the
	uid attribute of the authenticated user.

.. hint::

	When using OpenLDAP, the group membership is usually stored within attribute
	``memberUid`` of the group itself, and not within attribute ``memberOf`` of
	the user. In order to properly retrieve and associate groups for the user,
	you should use a filter of the form::

		(&(memberUid={USERUID})(objectClass=posixGroup))

.. warning::

	When using ActiveDirectory, you typically set the option ``Relation between
	groups and users`` to
	``User contains the list of its associated groups``. If so, you **must** add
	a line mapping the "usergroup" for your user. This mapping *will not* be
	actually used by TYPO3 but will let the LDAP engine know which attribute is
	used to evaluate the group membership.

	Example::

		usergroup = <memberOf>

	**Important:** This is a user mapping instruction.

	If you forget to do so, every group in LDAP will be imported to TYPO3 **and**
	your user will be a member of each and every one.


.. _admin-manual-primary-group:

Primary group of the user (gidNumber / primaryGroupID)
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

The primary group of a user is not necessarily part of its group membership and
is then not found by the filter above:

- With the POSIX schema (RFC 2307, typically OpenLDAP), it is only referenced by
  the attribute ``gidNumber`` of the user and the group does not list the user
  in its ``memberUid``.
- With ActiveDirectory, it is referenced by the attribute ``primaryGroupID`` of
  the user (typically "Domain Users", 513) and is not part of ``memberOf``.

Enable the option ``Include the primary group of the user (gidNumber /
primaryGroupID)`` of the LDAP configuration to add this group to the groups of
the user. The group is searched below the base DN of the groups (and is not
affected by the filter above), as:

- the entry whose ``objectSid`` is the one of the user with its last part
  replaced by ``primaryGroupID``, if the user has both attributes
  (ActiveDirectory), otherwise
- the entry of class ``posixGroup`` having the same ``gidNumber`` as the user.

The option works with both values of ``Relation between groups and users`` and
a group the user is already a member of is not added twice.

.. note::

	The option is disabled by default because these attributes are optional.
	Users without any of them are not affected.

.. warning::

	Make sure that the base DN of the groups includes the primary group (e.g.,
	``CN=Users`` for "Domain Users"). For ActiveDirectory, the character set
	of the LDAP server must be the one of TYPO3 (``utf-8``, the default), as the
	binary ``objectSid`` must not be converted.

.. _admin-manual-fegroups-mapping:
.. _admin-manual-begroups-mapping:

Mapping
^^^^^^^

Mapping to be used to fetch other attributes form the LDAP server that we would
like groups to have. Please see syntax and examples in the
:ref:`description of mapping for users <admin-manual-feusers-mapping>`.


.. _admin-manual-groups-synchronization:

Disabling the synchronization of groups
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

By default, groups found in LDAP are created in TYPO3 when users get imported
or log in, and kept up-to-date afterwards. If you want to import (or let log in)
your users but you do **not** want groups to be created or updated, enable
the following options in the extension configuration (:guilabel:`Admin Tools >
Settings > Extension Configuration > ig_ldap_sso_auth`):

- **Disable Frontend group synchronization** (``TYPO3FEGroupsNotSynchronize``)
- **Disable Backend group synchronization** (``TYPO3BEGroupsNotSynchronize``)

With these options enabled:

- No group is created nor updated from LDAP.
- Groups which already exist in TYPO3 and match a group of the user in LDAP (by
  their :term:`DN`) are still assigned to the user.
- Other groups of the user in LDAP are ignored.

.. note::

	These options are global: they apply to the import of users (command
	``ldap:importusers``, see :ref:`admin-manual-scheduler`) **and** to the
	authentication of users.

.. tip::

	In order to keep the groups manually assigned to a user in TYPO3, see option
	``Keep Frontend groups`` / ``Keep Backend groups`` instead.
