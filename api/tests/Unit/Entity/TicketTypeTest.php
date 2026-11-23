<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\Event;
use App\Entity\TicketType;
use App\Enum\EventStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TicketTypeTest extends TestCase
{
    private const string NOW = '2026-06-01 12:00';

    /**
     * @return iterable<string, array{EventStatus, ?string, ?string, string, bool}>
     */
    public static function saleWindows(): iterable
    {
        // status, salesStartAt, salesEndAt, event startsAt, expected
        yield 'published, no window' => [EventStatus::Published, null, null, '2026-07-01 20:00', true];
        yield 'draft event' => [EventStatus::Draft, null, null, '2026-07-01 20:00', false];
        yield 'cancelled event' => [EventStatus::Cancelled, null, null, '2026-07-01 20:00', false];
        yield 'sales not open yet' => [EventStatus::Published, '2026-06-02 10:00', null, '2026-07-01 20:00', false];
        yield 'inside the window' => [EventStatus::Published, '2026-05-01 10:00', '2026-06-30 23:59', '2026-07-01 20:00', true];
        yield 'sales closed' => [EventStatus::Published, null, '2026-06-01 11:59', '2026-07-01 20:00', false];
        yield 'event already started' => [EventStatus::Published, null, null, '2026-06-01 11:00', false];
    }

    #[DataProvider('saleWindows')]
    public function testIsOnSale(EventStatus $status, ?string $salesStart, ?string $salesEnd, string $eventStart, bool $expected): void
    {
        $event = (new Event())->setStartsAt(new \DateTimeImmutable($eventStart));
        $event->setStatus($status);

        $ticketType = (new TicketType())
            ->setEvent($event)
            ->setSalesStartAt(null === $salesStart ? null : new \DateTimeImmutable($salesStart))
            ->setSalesEndAt(null === $salesEnd ? null : new \DateTimeImmutable($salesEnd));

        self::assertSame($expected, $ticketType->isOnSale(new \DateTimeImmutable(self::NOW)));
    }

    public function testRemainingNeverGoesNegative(): void
    {
        $ticketType = (new TicketType())->setQuota(10);

        self::assertSame(10, $ticketType->getRemaining());
        self::assertFalse($ticketType->isSoldOut());

        $ticketType->setQuota(0);
        self::assertSame(0, $ticketType->getRemaining());
        self::assertTrue($ticketType->isSoldOut());
    }
}
