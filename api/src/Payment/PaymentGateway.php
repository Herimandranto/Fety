<?php

declare(strict_types=1);

namespace App\Payment;

use App\Entity\Order;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpFoundation\Request;

/**
 * A payment provider (Stripe, the demo "fake" provider...).
 *
 * The customer pays on the provider's hosted page; the order is only marked
 * paid when the provider's SIGNED webhook says so — never on the strength of
 * a browser redirect, which anyone can forge.
 */
#[AutoconfigureTag]
interface PaymentGateway
{
    /** Hosted payment page for this order. */
    public function startCheckout(Order $order, string $successUrl, string $cancelUrl): CheckoutRedirect;

    /** Best effort: closes a checkout page that must no longer be paid (order expired/cancelled). */
    public function cancelCheckout(string $checkoutReference): void;

    /**
     * Gives the money back. $idempotencyKey makes retries safe: the provider
     * refunds once even if we call twice (worker crash, network timeout...).
     */
    public function refund(string $paymentReference, int $amountCents, string $currency, string $idempotencyKey): void;

    /**
     * Verifies the signature and extracts the payment outcome.
     *
     * @return PaymentNotification|null null for event types we do not care about
     *
     * @throws InvalidWebhook when the request was not signed by the provider
     */
    public function parseWebhook(Request $request): ?PaymentNotification;
}
