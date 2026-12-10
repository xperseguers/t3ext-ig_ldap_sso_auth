.. _development-events-configuration:

Configuration records
=====================

The LDAP configuration records are loaded from the database. These events let
you alter them, e.g., to take the password of the LDAP server from the
environment instead of storing it in the database, or to provide records which
are not stored in the database.

Records are instances of :php:`Causal\IgLdapSsoAuth\Domain\Model\Configuration`.

.. note::

	These events replace the former option ``useExtConfConfiguration``, which has
	been removed in version 4.0.0.


.. _development-events-configuration-loaded:

ConfigurationLoadedEvent
------------------------

Dispatched when a list of configuration records has been loaded (all the
records, or the ones related to frontend or backend authentication).

:php:`getConfigurationRecords(): array`
	The list of configuration records.

:php:`setConfigurationRecords(array $configurationRecords): self`
	Replaces the list of configuration records.

:php:`addConfigurationRecord(Configuration $configurationRecord): self`
	Adds a configuration record to the list.


.. _development-events-configuration-custom:

CustomConfigurationEvent
------------------------

Dispatched when a configuration record has been loaded by its UID.

:php:`getConfigurationUid(): int`
	The UID which has been requested.

:php:`getConfigurationRecord(): ?Configuration`
	The record found in the database, :php:`null` if there is none.

:php:`setConfigurationRecord(?Configuration $configurationRecord): self`
	Replaces the record, or provides one if none was found.

.. code-block:: php

	use Causal\IgLdapSsoAuth\Event\ConfigurationLoadedEvent;
	use TYPO3\CMS\Core\Attribute\AsEventListener;

	#[AsEventListener(identifier: 'vendorname-extension/ldap-password')]
	final class PasswordFromEnvironment
	{
		public function __invoke(ConfigurationLoadedEvent $event): void
		{
			foreach ($event->getConfigurationRecords() as $configurationRecord) {
				$configurationRecord->setLdapPassword((string)getenv('LDAP_BIND_PASSWORD'));
			}
		}
	}

.. note::

	Listen to both events if you want to be sure that your changes apply however
	the record is requested.
