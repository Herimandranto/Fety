<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Give money back through the provider. Async and retried: the provider may
 * be down; the idempotency key guarantees a single refund anyway.
 */
final readonly class RefundPayment
{
    public function __construct(
        public string $provider,
        public string $paymentReference,
        public int $amountCents,
        public string $idempotencyKey,
        // Last, with a default: messages queued before the field existed still decode.
        public string $currency = 'EUR',
    ) {
    }
}
