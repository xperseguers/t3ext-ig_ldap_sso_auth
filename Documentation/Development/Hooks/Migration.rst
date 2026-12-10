.. _development-hooks-migration:

Migrating from hooks to events
==============================

Since version 4.1 the following hooks are deprecated: they still work, but
trigger a deprecation notice and will be removed in a future major version.
Migrate your code to listen to the corresponding PSR-14 event instead (see
:ref:`how to register a listener <development-events-registration>`).

.. list-table::
	:header-rows: 1
	:widths: 30 35 35

	* - Hook (:php:`$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['ig_ldap_sso_auth']`)
	  - Interface
	  - Replaced by
	* - ``attributesProcessing``
	  - :php:`AttributesProcessorInterface`
	  - :ref:`AttributesProcessingEvent <development-events-ldap>`
	* - ``extraDataProcessing``
	  - :php:`ExtraDataProcessorInterface`
	  - :ref:`UserAddedEvent and UserUpdatedEvent <development-events-users-addedupdated>`
	* - ``getGroupsProcessing``
	  - :php:`GetGroupsProcessorInterface`
	  - :ref:`AfterComputeUserGroupsEvent <development-events-groups-aftercompute>`

.. note::

	The hook ``extraMergeField``, which lets you define
	:ref:`custom mapping markers <development-extramergefield>`, is **not**
	deprecated: there is no event for it.

.. important::

	As soon as one of the hooks ``extraDataProcessing``, ``getGroupsProcessing``
	or ``extraMergeField`` is registered, the extension fetches **all** the
	attributes of the users from LDAP. Without them (and unless the mapping uses
	TypoScript) only the attributes used by the mapping are fetched. If your code
	relies on other attributes, reference them in your mapping.


.. _development-hooks-migration-attributes:

Post-processing LDAP attributes
-------------------------------

Before:

.. code-block:: php

	// ext_localconf.php
	$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['ig_ldap_sso_auth']['attributesProcessing'][]
		= \VendorName\Extension\AttributesProcessor::class;

	// Class implementing \Causal\IgLdapSsoAuth\Utility\AttributesProcessorInterface
	public function processAttributes($link, $entry, array &$attributes): void
	{
		$attributes['fullname'] = ['count' => 1, 0 => $attributes['givenname'][0] . ' ' . $attributes['sn'][0]];
	}

After:

.. code-block:: php

	#[AsEventListener(identifier: 'vendorname-extension/ldap-fullname')]
	final class AddFullName
	{
		public function __invoke(AttributesProcessingEvent $event): void
		{
			// $link is $event->getConnection(), $entry is $event->getEntry()
			$attributes = $event->getAttributes();
			$attributes['fullname'] = ['count' => 1, 0 => $attributes['givenname'][0] . ' ' . $attributes['sn'][0]];
			$event->setAttributes($attributes);
		}
	}


.. _development-hooks-migration-extradata:

Importing data to other tables
------------------------------

Before:

.. code-block:: php

	// Class implementing \Causal\IgLdapSsoAuth\Utility\ExtraDataProcessorInterface
	public function processExtraData(string $table, array $user): void
	{
		$extraData = $user['__extraData'];
		// ...
	}

After (the event is dispatched after the user has been created or updated, thus
listen to both events if you need to handle both cases):

.. code-block:: php

	#[AsEventListener(identifier: 'vendorname-extension/ldap-extradata-added', event: UserAddedEvent::class)]
	#[AsEventListener(identifier: 'vendorname-extension/ldap-extradata-updated', event: UserUpdatedEvent::class)]
	final class HandleExtraData
	{
		public function __invoke(UserAddedEvent|UserUpdatedEvent $event): void
		{
			$table = $event->getTable();
			$user = $event->getData();
			$extraData = $event->getExtraData(); // null if there is none
			// ...
		}
	}


.. _development-hooks-migration-groups:

Post-processing the attached groups of a user
---------------------------------------------

Before:

.. code-block:: php

	// Class implementing \Causal\IgLdapSsoAuth\Utility\GetGroupsProcessorInterface
	public function getUserGroups(string $groupTable, array $ldapUser, array &$userGroups): void
	{
		// Alter $userGroups (passed by reference)
	}

After:

.. code-block:: php

	#[AsEventListener(identifier: 'vendorname-extension/ldap-groups')]
	final class ProcessGroups
	{
		public function __invoke(AfterComputeUserGroupsEvent $event): void
		{
			$groupTable = $event->getGroupTable();
			$ldapUser = $event->getLdapUser();
			$userGroups = $event->getTypo3Groups();
			// Alter $userGroups...
			$event->setTypo3Groups($userGroups);
		}
	}
