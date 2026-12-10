<?php

declare(strict_types=1);

/*
 * This file is part of the TYPO3 CMS project.
 *
 * It is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License, either version 2
 * of the License, or any later version.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 *
 * The TYPO3 project - inspiring people to share!
 */

namespace Causal\IgLdapSsoAuth\EventListener;

use Causal\IgLdapSsoAuth\Domain\Repository\ConfigurationRepository;
use Causal\IgLdapSsoAuth\Library\Configuration;
use Causal\IgLdapSsoAuth\Library\Ldap;
use Causal\IgLdapSsoAuth\Utility\CompatUtility;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Backend\Security\SudoMode\Event\SudoModeVerifyEvent;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;

/**
 * Verifies the password entered for the sudo mode (step-up authentication) against
 * the LDAP server(s) for the current backend user.
 *
 * If the password is not verified by LDAP, TYPO3 falls back to its own check.
 */
final class SudoModeVerifyEventListener
{
    public function __construct(
        private readonly ConfigurationRepository $configurationRepository,
        private readonly ExtensionConfiguration $extensionConfiguration,
        private readonly LoggerInterface $logger
    ) {}

    public function __invoke(SudoModeVerifyEvent $event): void
    {
        if ($event->isVerified() || $event->isUseInstallToolPassword()) {
            return;
        }

        // With SSO, users do not authenticate with a password, so there is nothing we may
        // verify against LDAP: the install tool password has to be used instead
        $settings = $this->extensionConfiguration->get('ig_ldap_sso_auth');
        if ($settings['enableBESSO'] ?? false) {
            return;
        }

        $backendUser = $GLOBALS['BE_USER'] ?? null;
        $username = (string)($backendUser?->user[$backendUser->username_column ?? 'username'] ?? '');
        if ($username === '') {
            return;
        }

        foreach ($this->configurationRepository->findAll() as $configurationRecord) {
            // Note: this changes the (static) configuration used by the extension
            Configuration::initialize(CompatUtility::getTypo3Mode('BE'), $configurationRecord);
            if (!Configuration::isEnabledForCurrentHost()) {
                continue;
            }

            $backendConfiguration = Configuration::getBackendConfiguration();
            $baseDn = $backendConfiguration['users']['basedn'] ?? '';
            $filter = $backendConfiguration['users']['filter'] ?? '';
            if ($baseDn === '' || $filter === '') {
                // Backend users are not handled by this configuration
                continue;
            }

            if (Configuration::getValue('forceLowerCaseUsername')) {
                $username = strtolower($username);
            }

            $ldap = Ldap::getInstance();
            try {
                if (
                    $ldap->connect(Configuration::getLdapConfiguration())
                    && $ldap->validateUser($username, $event->getPassword(), $baseDn, $filter) !== false
                ) {
                    $event->setVerified(true);
                    return;
                }
            } catch (\Throwable $e) {
                // Do not break the sudo mode dialog because of an unavailable LDAP server, TYPO3
                // falls back to its own verification
                $this->logger->error('Could not verify the sudo mode password with LDAP: ' . $e->getMessage(), [
                    'configuration' => $configurationRecord->getUid(),
                    'exception' => $e,
                ]);
            } finally {
                $ldap->disconnect();
            }
        }
    }
}
