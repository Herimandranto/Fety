<?php

declare(strict_types=1);

namespace App\Payment;

use Symfony\Component\Serializer\Attribute\Groups;

/**
 * Response of POST /api/orders/{id}/checkout: where to send the customer.
 */
final readonly class CheckoutRedirect
{
    public function __construct(
        #[Groups(['checkout:read'])]
        public string $provider,
        /** Provider-side id of the checkout page (Stripe: cs_...). */
        #[Groups(['checkout:read'])]
        public string $checkoutReference,
        #[Groups(['checkout:read'])]
        public string $url,
    ) {
    }
}
