<?php

declare(strict_types=1);

namespace App\Payment\Gateway;

use App\Entity\Order;
use App\Money\Currency;
use App\Payment\CheckoutRedirect;
use App\Payment\InvalidWebhook;
use App\Payment\PaymentGateway;
use App\Payment\PaymentNotification;
use Psr\Clock\ClockInterface;
use Stripe\Checkout\Session;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Exception\UnexpectedValueException;
use Stripe\StripeClient;
use Stripe\Webhook;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

/**
 * Stripe Checkout (hosted payment page). Test mode keys: card 4242 4242 4242 4242.
 *
 * Local webhooks: stripe listen --forward-to localhost:8000/api/webhooks/stripe
 */
#[AsTaggedItem('stripe')]
final class StripeGateway implements PaymentGateway
{
    /** Stripe refuses a checkout session living less than 30 minutes. */
    private const int MIN_SESSION_MINUTES = 31;

    private ?StripeClient $client = null;

    public function __construct(
        #[Autowire('%env(STRIPE_SECRET_KEY)%')]
        private readonly string $secretKey,
        #[Autowire('%env(STRIPE_WEBHOOK_SECRET)%')]
        private readonly string $webhookSecret,
        private readonly ClockInterface $clock,
    ) {
    }

    public function startCheckout(Order $order, string $successUrl, string $cancelUrl): CheckoutRedirect
    {
        $orderId = $order->getId()->toRfc4122();
        $description = implode(', ', array_map(
            static fn ($item): string => $item->getQuantity().' × '.$item->getLabel(),
            $order->getItems()->toArray(),
        ));

        // The session outlives our 15 min hold: when the order expires first,
        // the session is expired too (CancelCheckoutSession) and a payment that
        // still slips through is refunded automatically.
        $expiresAt = max($order->getExpiresAt(), $this->clock->now()->modify('+'.self::MIN_SESSION_MINUTES.' minutes'));

        $session = $this->client()->checkout->sessions->create([
            'mode' => 'payment',
            'client_reference_id' => $orderId,
            'metadata' => ['order_id' => $orderId, 'reference' => $order->getReference()],
            'payment_intent_data' => ['metadata' => ['order_id' => $orderId]],
            'customer_email' => $order->getCustomer()->getEmail(),
            // One line with the final amount: the promo discount is already applied.
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => strtolower($order->getCurrency()),
                    // Stripe wants whole units for zero-decimal currencies (ariary).
                    'unit_amount' => Currency::toProvider($order->getTotalCents(), $order->getCurrency()),
                    'product_data' => [
                        'name' => \sprintf('%s — commande %s', $order->getEvent()->getTitle(), $order->getReference()),
                        'description' => $description,
                    ],
                ],
            ]],
            'expires_at' => $expiresAt->getTimestamp(),
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
        ], ['idempotency_key' => 'checkout-'.$orderId.'-'.$order->getExpiresAt()->getTimestamp()]);

        return new CheckoutRedirect('stripe', $session->id, (string) $session->url);
    }

    public function cancelCheckout(string $checkoutReference): void
    {
        $session = $this->client()->checkout->sessions->retrieve($checkoutReference);
        if (Session::STATUS_OPEN === $session->status) {
            $this->client()->checkout->sessions->expire($checkoutReference);
        }
    }

    public function refund(string $paymentReference, int $amountCents, string $currency, string $idempotencyKey): void
    {
        $this->client()->refunds->create(
            ['payment_intent' => $paymentReference, 'amount' => Currency::toProvider($amountCents, $currency)],
            ['idempotency_key' => $idempotencyKey],
        );
    }

    public function parseWebhook(Request $request): ?PaymentNotification
    {
        try {
            $event = Webhook::constructEvent(
                $request->getContent(),
                (string) $request->headers->get('Stripe-Signature'),
                $this->webhookSecret,
            );
        } catch (SignatureVerificationException|UnexpectedValueException $e) {
            throw new InvalidWebhook('Invalid Stripe webhook: '.$e->getMessage(), previous: $e);
        }

        // "completed" with payment_status "paid" for cards; async methods
        // (SEPA...) complete unpaid and confirm later with async_payment_succeeded.
        if (!\in_array($event->type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)) {
            return null;
        }

        /** @var Session $session */
        $session = $event->data->object;
        $orderId = $session->metadata['order_id'] ?? null;
        if ('paid' !== $session->payment_status || !\is_string($orderId) || !Uuid::isValid($orderId)) {
            return null;
        }

        $paymentIntent = $session->payment_intent;

        return new PaymentNotification(
            provider: 'stripe',
            eventId: $event->id,
            orderId: Uuid::fromString($orderId),
            paymentReference: \is_string($paymentIntent) ? $paymentIntent : (string) $paymentIntent?->id,
            amountCents: Currency::fromProvider((int) $session->amount_total, (string) $session->currency),
            currency: strtoupper((string) $session->currency),
        );
    }

    private function client(): StripeClient
    {
        if ('' === $this->secretKey) {
            throw new \LogicException('STRIPE_SECRET_KEY is not configured.');
        }

        return $this->client ??= new StripeClient($this->secretKey);
    }
}
