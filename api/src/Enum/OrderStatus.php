<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Places of the "order" workflow (config/packages/workflow.yaml).
 */
enum OrderStatus: string
{
    /** Seats are held, waiting for payment (limited in time). */
    case Pending = 'pending';
    case Paid = 'paid';
    /** Cancelled by the customer before payment. */
    case Cancelled = 'cancelled';
    /** Payment not received in time: seats released. */
    case Expired = 'expired';
    case Refunded = 'refunded';

    /**
     * Statuses whose seats count against the ticket type quota.
     *
     * @return list<self>
     */
    public static function holdingSeats(): array
    {
        return [self::Pending, self::Paid];
    }
}
