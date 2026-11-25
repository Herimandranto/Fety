<?php

declare(strict_types=1);

namespace App\Message;

use Symfony\Component\Uid\Uuid;

/** Apply a recorded payment notification (App\Entity\PaymentEvent) to its order. */
final readonly class ProcessPaymentEvent
{
    public function __construct(
        public Uuid $paymentEventId,
    ) {
    }
}
