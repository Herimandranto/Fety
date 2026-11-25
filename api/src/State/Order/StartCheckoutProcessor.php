<?php

declare(strict_types=1);

namespace App\State\Order;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Checkout\CheckoutViolation;
use App\Entity\Order;
use App\Payment\CheckoutRedirect;
use App\Payment\PaymentGateways;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * POST /api/orders/{id}/checkout → URL of the provider's payment page.
 *
 * May be called again (page closed by mistake): a new page is opened and
 * becomes the order's current one. If two pages end up paid, the second
 * payment is refunded automatically (PaymentOutcome::DuplicateRefunded).
 *
 * @implements ProcessorInterface<Order, CheckoutRedirect>
 */
final readonly class StartCheckoutProcessor implements ProcessorInterface
{
    public function __construct(
        private PaymentGateways $gateways,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        #[Autowire('%env(FRONT_URL)%')]
        private string $frontUrl,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): CheckoutRedirect
    {
        $order = $data;
        if (!$order->isPending() || $order->getExpiresAt() <= $this->clock->now()) {
            throw CheckoutViolation::at('status', 'Cette commande ne peut plus être payée : refaites votre panier.');
        }

        $orderUrl = rtrim($this->frontUrl, '/').'/orders/'.$order->getId();
        $redirect = $this->gateways->current()->startCheckout($order, $orderUrl.'?payment=success', $orderUrl.'?payment=cancelled');

        $order->setPaymentReference($redirect->provider, $redirect->checkoutReference);
        $this->entityManager->flush();

        return $redirect;
    }
}
