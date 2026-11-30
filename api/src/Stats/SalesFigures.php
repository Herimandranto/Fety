<?php

declare(strict_types=1);

namespace App\Stats;

use ApiPlatform\Metadata\ApiProperty;

/**
 * The cached part of an event's statistics: everything that only changes
 * when an order or a ticket type changes.
 */
final readonly class SalesFigures
{
    public function __construct(
        #[ApiProperty(genId: false)]
        public SalesSummary $summary,
        /** @var list<TicketTypeSales> */
        #[ApiProperty(genId: false)]
        public array $ticketTypes,
        /** @var list<DailySales> */
        #[ApiProperty(genId: false)]
        public array $salesByDay,
        /** When these figures were computed (they may come from the cache). */
        public \DateTimeImmutable $computedAt,
    ) {
    }
}
