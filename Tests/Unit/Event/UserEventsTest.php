<?php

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

namespace Causal\IgLdapSsoAuth\Tests\Unit\Event;

use Causal\IgLdapSsoAuth\Event\UserAddedEvent;
use Causal\IgLdapSsoAuth\Event\UserUpdatedEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * Test cases for the PSR-14 events dispatched when a user is created or updated.
 */
class UserEventsTest extends UnitTestCase
{
    /**
     * @return array<string, array{class-string<UserAddedEvent|UserUpdatedEvent>}>
     */
    public static function eventProvider(): array
    {
        return [
            'added' => [UserAddedEvent::class],
            'updated' => [UserUpdatedEvent::class],
        ];
    }

    /**
     * @param class-string<UserAddedEvent|UserUpdatedEvent> $eventClass
     */
    #[Test]
    #[DataProvider('eventProvider')]
    public function eventExposesTableDataAndExtraData(string $eventClass): void
    {
        $data = ['username' => 'newton'];
        $extraData = ['department' => 'Physics'];

        $event = new $eventClass('fe_users', $data, $extraData);

        self::assertSame('fe_users', $event->getTable());
        self::assertSame($data, $event->getData());
        self::assertSame($extraData, $event->getExtraData());
    }

    /**
     * @param class-string<UserAddedEvent|UserUpdatedEvent> $eventClass
     */
    #[Test]
    #[DataProvider('eventProvider')]
    public function extraDataIsOptional(string $eventClass): void
    {
        $event = new $eventClass('fe_users', ['username' => 'newton']);

        self::assertNull($event->getExtraData());
    }
}
