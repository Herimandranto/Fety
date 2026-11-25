<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * What processing a payment notification led to (kept on PaymentEvent for audit).
 */
enum PaymentOutcome: string
{
    case Paid = 'paid';
    /** Same payment notified again (provider retry): nothing to do. */
    case AlreadyPaid = 'already_paid';
    /** Paid after the hold ended (order expired or cancelled): money given back. */
    case LateRefunded = 'late_refunded';
    /** Amount or currency differ from the order: never confirm, give the money back. */
    case MismatchRefunded = 'mismatch_refunded';
    /** A second checkout page of an already paid order was paid too. */
    case DuplicateRefunded = 'duplicate_refunded';
    case UnknownOrder = 'unknown_order';

    public function needsRefund(): bool
    {
        return \in_array($this, [self::LateRefunded, self::MismatchRefunded, self::DuplicateRefunded], true);
    }
}
