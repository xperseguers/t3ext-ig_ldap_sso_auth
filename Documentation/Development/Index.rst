.. _development:

Development
===========

This chapter describes some internals of the ig_ldap_sso_auth extension to let
you extend it easily.


.. _development-events:

PSR-14 events
-------------

The extension dispatches `PSR-14 events <https://docs.typo3.org/m/typo3/reference-coreapi/main/en-us/ApiOverview/Events/EventDispatcher/Index.html>`__
at the important steps of the synchronization between LDAP and TYPO3, to let
your own extension react to them or alter the data.

.. toctree::
	:maxdepth: 1

	Events/Index
	Events/Users
	Events/Groups
	Events/Ldap
	Events/Authentication
	Events/Configuration


.. _development-hooks:

Hooks
-----

Hooks are the legacy way of extending the extension. All of them but one have
been replaced by PSR-14 events and are deprecated.

.. toctree::
	:maxdepth: 1

	Hooks/ExtraMergeField
	Hooks/Migration
