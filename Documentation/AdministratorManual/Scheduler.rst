.. _admin-manual-scheduler:

Scheduler automation
--------------------

The extension provides a Scheduler task for automating the import of users from
the configured LDAP servers.

The task comes with several options, as can be seen in the Scheduler module:

.. figure:: ../Images/configuration-scheduler.png
	:alt: Configuration of the Scheduler task

	Configuration options for the Scheduler task

The options are the following:

- **Mode:** Choose to import LDAP users who are not yet available in TYPO3 or
  only synchronize existing TYPO3 users with changes from LDAP.

  .. note::

      This setting will be used for corresponding user groups as well.

- **Context:** Choose to import only frontend users, backend users or both.

- **Configuration:** Choose which configuration to use (its UID), or use "all"
  (or 0) to automate import of users from all available configurations.

  .. tip::

     Disabled and deleted configurations are not considered when using "all".
     Moreover, a configuration created later on is automatically taken into
     account, no need to create a new task.

  The same applies to the command line:

  .. code-block:: bash

     vendor/bin/typo3 ldap:importusers all

  If the import fails for a configuration, the other ones are still processed
  and the command returns an error at the end.

- **Groups:** Groups are created and updated along with the users, unless you
  disabled the synchronization of groups in the extension configuration, see
  :ref:`admin-manual-groups-synchronization`.

- **Handling of missing users:** What to do with users which are not found on
  the LDAP server anymore. They can be deleted, disabled or left as is.

- **Handling of restored users:** If user has been deleted or disabled locally,
  it may be automatically restored upon import. Each user may be either
  un-deleted, re-enabled or both. It can be also left as is by choosing to do
  nothing.
