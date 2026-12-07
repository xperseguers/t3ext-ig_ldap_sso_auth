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

final class UserUpdatedEvent implements LdapEventInterface
{
    /**
     * @param string $table
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $extraData Data not stored in the database (see "__extraData")
     */
    public function __construct(
        protected readonly string $table,
        protected readonly array $data,
        protected readonly ?array $extraData = null
    ) {}

    /**
     * @return string
     */
    public function getTable(): string
    {
        return $this->table;
    }

    /**
     * @return array<string, mixed>
     */
    public function getData(): array
    {
        return $this->data;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getExtraData(): ?array
    {
        return $this->extraData;
    }
}
