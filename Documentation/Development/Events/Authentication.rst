.. _development-events-authentication:

Authentication
==============

AuthenticationFailedEvent
-------------------------

This event is dispatched when the authentication of a user failed with an LDAP
configuration. If there are several configurations, the extension then tries
the next one: the event is thus dispatched once per configuration which failed.

:php:`getInfo(): array`
	An array with the following keys:

	``username``
		The username as entered in the login form.

	``remote``
		The IP address and host name of the client.

	``diagnostic``
		The diagnostic given by the LDAP server (may be empty).

	``configUid``
		The UID of the LDAP configuration record which has been used.

.. code-block:: php

	use Causal\IgLdapSsoAuth\Event\AuthenticationFailedEvent;
	use Psr\Log\LoggerInterface;
	use TYPO3\CMS\Core\Attribute\AsEventListener;

	#[AsEventListener(identifier: 'vendorname-extension/ldap-login-failed')]
	final class AuditFailedLogins
	{
		public function __construct(private readonly LoggerInterface $logger) {}

		public function __invoke(AuthenticationFailedEvent $event): void
		{
			$this->logger->warning('LDAP login failed', $event->getInfo());
		}
	}
