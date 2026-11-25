<?php

declare(strict_types=1);

namespace App\Message;

use Symfony\Component\Uid\Uuid;

/**
 * An event was cancelled: refund its paid orders, cancel its pending ones.
 * Can be thousands of orders → never in the organizer's HTTP request.
 */
final readonly class SettleCancelledEvent
{
    public function __construct(
        public Uuid $eventId,
    ) {
    }
}
