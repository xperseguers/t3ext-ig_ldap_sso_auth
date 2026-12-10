.. _development-events-ldap:
.. _development-attributesprocessing:

Post-processing LDAP attributes
===============================

The event :php:`AttributesProcessingEvent` lets you post-process the
attributes fetched from LDAP. It is dispatched for each entry (user or group)
returned by the LDAP server, before the attributes are used.

:php:`getConnection(): \LDAP\Connection`
	The current LDAP link, as returned by :php:`ldap_connect()`.

:php:`getEntry()`
	The :php:`\LDAP\ResultEntry` of the entry in the search result.

:php:`getAttributes(): array`
	The attributes of the entry, in the format returned by
	:php:`ldap_get_attributes()` (values are lists with a ``count``), to which
	the key ``dn`` is added when fetching the entries of a search.

:php:`setAttributes(array $attributes): self`
	Replaces the attributes.

.. code-block:: php

	use Causal\IgLdapSsoAuth\Event\AttributesProcessingEvent;
	use TYPO3\CMS\Core\Attribute\AsEventListener;

	#[AsEventListener(identifier: 'vendorname-extension/ldap-fullname')]
	final class AddFullName
	{
		public function __invoke(AttributesProcessingEvent $event): void
		{
			$attributes = array_change_key_case($event->getAttributes(), CASE_LOWER);
			if (isset($attributes['givenname'][0], $attributes['sn'][0])) {
				$attributes['fullname'] = [
					'count' => 1,
					0 => $attributes['givenname'][0] . ' ' . $attributes['sn'][0],
				];
				$event->setAttributes($attributes);
			}
		}
	}

The new attribute ``fullname`` may then be used in a mapping like any other
attribute: ``realName = <fullname>``.

.. note::

	The extension only asks the LDAP server for the attributes used by the
	mapping. Unless the mapping of **users** uses TypoScript, in which case all the
	attributes of the users are fetched. If your listener needs other attributes,
	reference them in the mapping, e.g., by mapping them to an extra field (see
	:ref:`Importing data to other tables <admin-manual-import-tables>`).
