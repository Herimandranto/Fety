<?php

declare(strict_types=1);

namespace App\Payment;

use Symfony\Component\Uid\Uuid;

/**
 * "Order X was paid N cents", as told by a provider, in a provider-neutral shape.
 */
final readonly class PaymentNotification
{
    public function __construct(
        public string $provider,
        /** Provider's event id: the same event delivered twice has the same id. */
        public string $eventId,
        public Uuid $orderId,
        /** What a refund needs (Stripe: the PaymentIntent id). */
        public string $paymentReference,
        public int $amountCents,
        public string $currency,
    ) {
    }
}
