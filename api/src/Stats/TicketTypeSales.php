<?php

declare(strict_types=1);

namespace App\Stats;

final readonly class TicketTypeSales
{
    public function __construct(
        public string $id,
        public string $name,
        public int $priceCents,
        public int $quota,
        /** Seats of paid orders. */
        public int $sold,
        /** Seats held by orders waiting for payment. */
        public int $held,
        public int $available,
        /** sold / quota */
        public float $fillRate,
        /** Before order-level discounts. */
        public int $revenueCents,
    ) {
    }
}
