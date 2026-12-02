<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\RefundPayment;
use App\Payment\PaymentGateways;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A provider error throws → Messenger retries (3 times, backoff), then the
 * message lands in the "failed" transport for a human to look at.
 */
#[AsMessageHandler]
final readonly class RefundPaymentHandler
{
    public function __construct(
        private PaymentGateways $gateways,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(RefundPayment $message): void
    {
        if (!$this->gateways->has($message->provider)) {
            $this->logger->error('No gateway "{provider}" to refund {payment}.', ['provider' => $message->provider, 'payment' => $message->paymentReference]);

            return;
        }

        $this->gateways->get($message->provider)->refund($message->paymentReference, $message->amountCents, $message->currency, $message->idempotencyKey);
    }
}
