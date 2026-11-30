<?php

declare(strict_types=1);

namespace App\Stats;

/**
 * One day of the sales chart, in the event's time zone. Days without sales
 * are present with zeros: the front draws the series as is.
 */
final readonly class DailySales
{
    public function __construct(
        /** Y-m-d */
        public string $date,
        public int $orders,
        public int $tickets,
        public int $revenueCents,
    ) {
    }
}
