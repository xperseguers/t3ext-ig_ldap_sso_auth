.. _development-events-users:

Users
=====

.. _development-events-users-addedupdated:

UserAddedEvent and UserUpdatedEvent
-----------------------------------

These events are dispatched after a user has been created or updated in the
table :sql:`fe_users` or :sql:`be_users`, upon login or when users are imported
(command ``ldap:importusers`` or backend module).

:php:`getTable(): string`
	The name of the user table (either ``fe_users`` or ``be_users``).

:php:`getData(): array`
	The full user record, as stored in the database.

:php:`getExtraData(): ?array`
	The extra data, :php:`null` if there is none (see below).

.. code-block:: php

	use Causal\IgLdapSsoAuth\Event\UserAddedEvent;
	use TYPO3\CMS\Core\Attribute\AsEventListener;

	#[AsEventListener(identifier: 'vendorname-extension/ldap-user-added')]
	final class NotifyAboutNewLdapUser
	{
		public function __invoke(UserAddedEvent $event): void
		{
			if ($event->getTable() !== 'be_users') {
				return;
			}
			$user = $event->getData();
			// Send a welcome e-mail to $user['email'], ...
		}
	}


.. _development-extradataprocessing:
.. _admin-manual-import-tables:

Importing data to other tables
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

This extension does not directly provide a mechanism for mapping LDAP data to
other tables than those related to groups and users. However it is possible to
make it so that some data is not mapped to the users table but passed instead to
the events above, enabling a separate extension to handle that data.

Defining such data is easy. With the usual mapping syntax::

	local_field = ldap_field

Any ``local_field`` that does not exist in the mapped users table will be
considered "extra data". The ``local_field`` may have any special syntax that
suits your needs (for example "table__field") as long as it does not mess with
the mapping configuration itself.

.. warning::

	In previous versions of this extension (2.x) it was possible to use a dot for
	``local_field`` (e.g., ``table.field``).

	This is not supported anymore since you may use
	:ref:`TypoScript <admin-manual-feusers-mapping>` to post-process the mapping.
	We suggest that you use a double underscore character instead (``__``) as in
	``table__field``.

All fields considered to be extra data will be mapped to LDAP values as any
other field, but stored separately and passed to the events with
:php:`getExtraData()`: an associative array with the name of the field as key.
It is up to your extension to handle it as needed.

.. note:: This process exists only for users, not for groups.


.. _development-events-users-disableddeleted:

UserDisabledEvent and UserDeletedEvent
--------------------------------------

When users are synchronized, the users who are not found in LDAP anymore can be
disabled or deleted (option ``--missing-users`` of the command
``ldap:importusers``). One of these events is dispatched, **once per user
table**, after the users of a configuration have been disabled or deleted:

:php:`getTable(): string`
	The name of the user table (either ``fe_users`` or ``be_users``).

:php:`getConfigurationUid(): int`
	The UID of the LDAP configuration record whose users have been disabled or
	deleted. These users are the ones having this UID in the field
	``tx_igldapssoauth_id`` of the user table.

.. note::

	The events do not tell which users have been affected, only for which
	configuration.
