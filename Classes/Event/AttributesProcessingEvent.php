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

namespace Causal\IgLdapSsoAuth\Event;

use LDAP\Connection;

final class AttributesProcessingEvent implements LdapEventInterface
{
    /**
     * @param \LDAP\ResultEntry $entry
     * @param array<int|string, mixed> $attributes
     */
    public function __construct(
        protected readonly Connection $connection,
        protected readonly mixed /* \LDAP\ResultEntry */ $entry,
        protected array $attributes
    ) {}

    /**
     * @return Connection
     */
    public function getConnection(): Connection
    {
        return $this->connection;
    }

    /**
     * @return \LDAP\ResultEntry
     */
    public function getEntry()
    {
        return $this->entry;
    }

    /**
     * @return array<int|string, mixed>
     */
    public function getAttributes(): array
    {
        return $this->attributes;
    }

    /**
     * @param array<int|string, mixed> $attributes
     */
    public function setAttributes(array $attributes): self
    {
        $this->attributes = $attributes;
        return $this;
    }
}
