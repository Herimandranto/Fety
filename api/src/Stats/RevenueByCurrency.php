<?php

declare(strict_types=1);

namespace App\Stats;

/** Amounts in different currencies are never added together. */
final readonly class RevenueByCurrency
{
    public function __construct(
        public string $currency,
        public int $paidOrders,
        public int $netCents,
        public int $refundedCents,
    ) {
    }
}
