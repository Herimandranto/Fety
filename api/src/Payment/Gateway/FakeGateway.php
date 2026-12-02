<?php

declare(strict_types=1);

namespace App\Payment\Gateway;

use App\Entity\Order;
use App\Payment\CheckoutRedirect;
use App\Payment\InvalidWebhook;
use App\Payment\PaymentGateway;
use App\Payment\PaymentNotification;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

/**
 * Demo provider: no account, no card. The "payment page" is a page of the
 * front-end that calls POST /api/orders/{id}/fake-payment, which goes
 * through the exact same webhook pipeline as Stripe (signed notification →
 * inbox → async processing).
 *
 * Webhook body: {"id", "orderId", "paymentReference", "amountCents", "currency"},
 * header "Fake-Signature: <hex HMAC-SHA256 of the body with FAKE_PAYMENT_SECRET>".
 */
#[AsTaggedItem('fake')]
final readonly class FakeGateway implements PaymentGateway
{
    public function __construct(
        #[Autowire('%env(FRONT_URL)%')]
        private string $frontUrl,
        #[Autowire('%env(FAKE_PAYMENT_SECRET)%')]
        private string $secret,
        private LoggerInterface $logger,
    ) {
    }

    public function startCheckout(Order $order, string $successUrl, string $cancelUrl): CheckoutRedirect
    {
        $reference = 'fake_cs_'.bin2hex(random_bytes(8));

        return new CheckoutRedirect('fake', $reference, \sprintf(
            '%s/fake-checkout/%s?order=%s',
            rtrim($this->frontUrl, '/'),
            $reference,
            $order->getId(),
        ));
    }

    public function cancelCheckout(string $checkoutReference): void
    {
    }

    public function refund(string $paymentReference, int $amountCents, string $currency, string $idempotencyKey): void
    {
        $this->logger->info('[fake] refunded {amount} cents of {payment}', ['amount' => $amountCents, 'payment' => $paymentReference]);
    }

    public function parseWebhook(Request $request): PaymentNotification
    {
        $body = $request->getContent();
        if (!hash_equals($this->sign($body), (string) $request->headers->get('Fake-Signature'))) {
            throw new InvalidWebhook('Invalid fake webhook signature.');
        }

        try {
            /** @var array{id?: mixed, orderId?: mixed, paymentReference?: mixed, amountCents?: mixed, currency?: mixed} $data */
            $data = json_decode($body, true, 4, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidWebhook('Malformed fake webhook.', previous: $e);
        }

        if (!\is_string($data['id'] ?? null) || !\is_string($data['orderId'] ?? null) || !Uuid::isValid($data['orderId'])
            || !\is_string($data['paymentReference'] ?? null) || !\is_int($data['amountCents'] ?? null) || !\is_string($data['currency'] ?? null)) {
            throw new InvalidWebhook('Incomplete fake webhook.');
        }

        return new PaymentNotification('fake', $data['id'], Uuid::fromString($data['orderId']), $data['paymentReference'], $data['amountCents'], $data['currency']);
    }

    /** Builds a signed webhook request body + signature, as the provider would. */
    public function sign(string $body): string
    {
        return hash_hmac('sha256', $body, $this->secret);
    }
}
