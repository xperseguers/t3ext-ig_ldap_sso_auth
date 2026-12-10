.. _development-events-groups:

Groups
======

.. _development-events-groups-addedupdated:

GroupAddedEvent and GroupUpdatedEvent
-------------------------------------

These events are dispatched after a user group has been created or updated in the
table :sql:`fe_groups` or :sql:`be_groups`.

:php:`getTable(): string`
	The name of the group table (either ``fe_groups`` or ``be_groups``).

:php:`getData(): array`
	The full group record, as stored in the database.


.. _development-events-groups-aftercompute:
.. _development-getgroupsprocessing:

AfterComputeUserGroupsEvent
---------------------------

This event lets you post-process the TYPO3 groups which will be attached to a
user. It is dispatched once the LDAP groups of the user have been retrieved and
mapped to TYPO3 groups (which have been created or updated if needed).

:php:`getLdapUser(): array`
	The full LDAP data of the user being processed.

:php:`getConfiguration(): array`
	The configuration being used (including the mapping of users and groups).

:php:`getGroupTable(): string`
	The name of the table of the groups (``be_groups`` vs. ``fe_groups``).

:php:`getTypo3Groups(): array`
	The TYPO3 group records which will be attached to the user.

:php:`setTypo3Groups(array $typo3Groups): self`
	Replaces the list of groups, so that you can add or remove groups.

.. code-block:: php

	use Causal\IgLdapSsoAuth\Event\AfterComputeUserGroupsEvent;
	use TYPO3\CMS\Core\Attribute\AsEventListener;

	#[AsEventListener(identifier: 'vendorname-extension/ldap-groups')]
	final class RemoveTechnicalGroups
	{
		public function __invoke(AfterComputeUserGroupsEvent $event): void
		{
			$groups = array_filter(
				$event->getTypo3Groups(),
				static fn (array $group): bool => !str_starts_with((string)$group['title'], 'tmp-')
			);
			$event->setTypo3Groups(array_values($groups));
		}
	}
