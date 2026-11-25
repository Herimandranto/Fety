<?php

declare(strict_types=1);

namespace App\Message;

/** Close the provider's payment page of an order that can no longer be paid. */
final readonly class CancelCheckoutSession
{
    public function __construct(
        public string $provider,
        public string $checkoutReference,
    ) {
    }
}
