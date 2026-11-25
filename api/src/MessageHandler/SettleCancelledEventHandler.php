<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Checkout\OrderLifecycle;
use App\Entity\Event;
use App\Entity\Order;
use App\Enum\EventStatus;
use App\Enum\OrderStatus;
use App\Message\SettleCancelledEvent;
use App\Repository\OrderRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Every order of a cancelled event: paid → refunded, pending → cancelled.
 * Each order in its own locked transaction (OrderLifecycle), so a retry
 * after a crash just picks up the orders still left.
 */
#[AsMessageHandler]
final readonly class SettleCancelledEventHandler
{
    public function __construct(
        private OrderRepository $orders,
        private OrderLifecycle $lifecycle,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(SettleCancelledEvent $message): void
    {
        // The message is queued during the transition, before the flush: if
        // that flush failed, the event is not cancelled — refund nobody.
        $event = $this->entityManager->find(Event::class, $message->eventId);
        if (null === $event || EventStatus::Cancelled !== $event->getStatus()) {
            $this->logger->warning('Event {event} is not cancelled, orders left untouched.', ['event' => $message->eventId]);

            return;
        }

        $settled = 0;
        foreach ($this->orders->findIdsByEventAndStatus($message->eventId, OrderStatus::holdingSeats()) as $orderId) {
            $order = $this->entityManager->find(Order::class, $orderId);
            if (null === $order) {
                continue;
            }

            match ($order->getStatus()) {
                OrderStatus::Paid => $this->lifecycle->refund($order),
                OrderStatus::Pending => $this->lifecycle->cancel($order),
                default => null,
            };
            ++$settled;
        }
        // (no detach() per order: its items would stay managed and break the next flush)
        $this->entityManager->clear();

        $this->logger->info('Cancelled event {event}: {count} order(s) settled.', ['event' => $message->eventId, 'count' => $settled]);
    }
}
