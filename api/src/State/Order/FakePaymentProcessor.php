<?php

declare(strict_types=1);

namespace App\State\Order;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Checkout\CheckoutViolation;
use App\Entity\Order;
use App\Payment\PaymentInbox;
use App\Payment\PaymentNotification;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * POST /api/orders/{id}/fake-payment: the "Pay" button of the demo payment
 * page. Produces exactly what a provider webhook would (a notification in
 * the inbox), so the demo exercises the real asynchronous pipeline: the
 * response is 202 and the order turns "paid" once the worker has run.
 *
 * @implements ProcessorInterface<Order, Order>
 */
final readonly class FakePaymentProcessor implements ProcessorInterface
{
    public function __construct(
        private PaymentInbox $inbox,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Order
    {
        $order = $data;
        if ('fake' !== $order->getPaymentProvider()) {
            // Only orders whose checkout was opened with the fake provider.
            throw new NotFoundHttpException();
        }
        if (!$order->isPending()) {
            throw CheckoutViolation::at('status', 'Cette commande n\'est plus en attente de paiement.');
        }

        $this->inbox->receive(new PaymentNotification(
            provider: 'fake',
            eventId: 'fake_evt_'.bin2hex(random_bytes(8)),
            orderId: $order->getId(),
            paymentReference: 'fake_pi_'.bin2hex(random_bytes(8)),
            amountCents: $order->getTotalCents(),
            currency: $order->getCurrency(),
        ));

        return $order;
    }
}
