<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\CancelCheckoutSession;
use App\Payment\PaymentGateways;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class CancelCheckoutSessionHandler
{
    public function __construct(
        private PaymentGateways $gateways,
    ) {
    }

    public function __invoke(CancelCheckoutSession $message): void
    {
        if ($this->gateways->has($message->provider)) {
            $this->gateways->get($message->provider)->cancelCheckout($message->checkoutReference);
        }
    }
}
