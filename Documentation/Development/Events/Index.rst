.. _development-events-overview:

Overview
========

The extension dispatches PSR-14 events, which replace the former hooks (since
version 4.1, see :ref:`Migrating from hooks to events <development-hooks-migration>`).
All the events live in the namespace :php:`Causal\IgLdapSsoAuth\Event`.

.. list-table::
	:header-rows: 1
	:widths: 30 55 15

	* - Event
	  - Dispatched
	  - Alters data
	* - :ref:`UserAddedEvent <development-events-users>`
	  - After a user has been created in TYPO3
	  - No
	* - :ref:`UserUpdatedEvent <development-events-users>`
	  - After a user has been updated in TYPO3
	  - No
	* - :ref:`UserDisabledEvent <development-events-users>`
	  - After the users of a configuration missing from LDAP have been disabled
	  - No
	* - :ref:`UserDeletedEvent <development-events-users>`
	  - After the users of a configuration missing from LDAP have been deleted
	  - No
	* - :ref:`GroupAddedEvent <development-events-groups>`
	  - After a group has been created in TYPO3
	  - No
	* - :ref:`GroupUpdatedEvent <development-events-groups>`
	  - After a group has been updated in TYPO3
	  - No
	* - :ref:`AfterComputeUserGroupsEvent <development-events-groups-aftercompute>`
	  - After the groups of a user have been computed
	  - Yes
	* - :ref:`AttributesProcessingEvent <development-events-ldap>`
	  - For each entry fetched from the LDAP server
	  - Yes
	* - :ref:`AuthenticationFailedEvent <development-events-authentication>`
	  - When the authentication of a user failed with a configuration
	  - No
	* - :ref:`ConfigurationLoadedEvent <development-events-configuration>`
	  - After configuration records have been loaded
	  - Yes
	* - :ref:`CustomConfigurationEvent <development-events-configuration>`
	  - After a configuration record has been loaded by its UID
	  - Yes


.. _development-events-registration:

Registering a listener
----------------------

In your own extension, create a listener, a class with a method
(:php:`__invoke()` by default) receiving the event, and register it with the
PHP attribute :php:`#[AsEventListener]`:

.. code-block:: php

	namespace VendorName\Extension\EventListener;

	use Causal\IgLdapSsoAuth\Event\UserAddedEvent;
	use TYPO3\CMS\Core\Attribute\AsEventListener;

	#[AsEventListener(identifier: 'vendorname-extension/ldap-user-added')]
	final class NotifyAboutNewLdapUser
	{
		public function __invoke(UserAddedEvent $event): void
		{
			// ...
		}
	}

Alternatively, register it in your extension's :file:`Configuration/Services.yaml`:

.. code-block:: yaml

	services:
	  VendorName\Extension\EventListener\NotifyAboutNewLdapUser:
		tags:
		  - name: event.listener
			identifier: 'vendorname-extension/ldap-user-added'
			event: Causal\IgLdapSsoAuth\Event\UserAddedEvent

.. note::

	Most of the events are read-only: the data they carry has already been
	stored when they are dispatched. The events listed as altering data offer
	setters to change what the extension is going to use afterwards.
