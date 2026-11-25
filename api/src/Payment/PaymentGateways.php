<?php

declare(strict_types=1);

namespace App\Payment;

use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;

/**
 * Gateways by name ("stripe", "fake"). New checkouts use the one configured
 * in PAYMENT_PROVIDER; webhooks and refunds use the one that took the money.
 */
final readonly class PaymentGateways
{
    public function __construct(
        #[AutowireLocator(PaymentGateway::class)]
        private ContainerInterface $gateways,
        #[Autowire('%env(PAYMENT_PROVIDER)%')]
        private string $currentProvider,
    ) {
    }

    public function current(): PaymentGateway
    {
        return $this->get($this->currentProvider);
    }

    public function currentName(): string
    {
        return $this->currentProvider;
    }

    public function has(string $provider): bool
    {
        return $this->gateways->has($provider);
    }

    public function get(string $provider): PaymentGateway
    {
        $gateway = $this->gateways->get($provider);
        \assert($gateway instanceof PaymentGateway);

        return $gateway;
    }
}
