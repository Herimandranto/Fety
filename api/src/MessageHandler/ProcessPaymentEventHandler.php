<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Checkout\OrderLifecycle;
use App\Entity\PaymentEvent;
use App\Message\ProcessPaymentEvent;
use App\Payment\PaymentNotification;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Safe to run twice (Messenger retries, redelivery after a worker crash):
 * a processed event is skipped, and OrderLifecycle::confirmPayment() itself
 * recognises a payment it already applied.
 */
#[AsMessageHandler]
final readonly class ProcessPaymentEventHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private OrderLifecycle $lifecycle,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ProcessPaymentEvent $message): void
    {
        $event = $this->entityManager->find(PaymentEvent::class, $message->paymentEventId);
        if (null === $event || $event->isProcessed()) {
            return;
        }

        $outcome = $this->lifecycle->confirmPayment(new PaymentNotification(
            $event->getProvider(),
            $event->getExternalId(),
            $event->getOrderId(),
            $event->getPaymentReference(),
            $event->getAmountCents(),
            $event->getCurrency(),
        ));

        $event->markProcessed($outcome, $this->clock->now());
        $this->entityManager->flush();

        $this->logger->log($outcome->needsRefund() ? 'warning' : 'info', 'Payment {payment} for order {order}: {outcome}', [
            'payment' => $event->getPaymentReference(),
            'order' => $event->getOrderId(),
            'outcome' => $outcome->value,
        ]);
    }
}
