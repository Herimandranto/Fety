<?php

declare(strict_types=1);

namespace App\Stats;

/**
 * Money definitions:
 *  - grossCents    every order that was ever paid (paid + later refunded)
 *  - refundedCents given back (refunded orders)
 *  - netCents      kept: grossCents - refundedCents
 *  - discountCents promo code discounts on the orders still paid
 */
final readonly class SalesSummary
{
    public function __construct(
        /** Sum of the ticket type quotas. */
        public int $capacity,
        public int $sold,
        public int $held,
        public int $available,
        /** sold / capacity */
        public float $fillRate,
        /** @var array<string, int> number of orders per status (all statuses present) */
        public array $orders,
        public int $grossCents,
        public int $refundedCents,
        public int $netCents,
        public int $discountCents,
        public int $averageOrderCents,
    ) {
    }
}
