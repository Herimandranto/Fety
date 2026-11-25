<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Checkout\OrderLifecycle;
use App\Message\ExpirePendingOrders;
use App\Repository\OrderRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Each order is expired in its own short transaction (see OrderLifecycle):
 * one failing order does not block the others, and row locks are held for
 * milliseconds only.
 */
#[AsMessageHandler]
final readonly class ExpirePendingOrdersHandler
{
    private const int BATCH_SIZE = 200;

    public function __construct(
        private OrderRepository $orders,
        private OrderLifecycle $lifecycle,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /** @return int number of orders expired */
    public function __invoke(ExpirePendingOrders $message): int
    {
        $expired = 0;
        foreach ($this->orders->findExpiredPendingIds($this->clock->now(), self::BATCH_SIZE) as $orderId) {
            try {
                if ($this->lifecycle->expire($orderId)) {
                    ++$expired;
                }
            } catch (\Throwable $e) {
                $this->logger->error('Order {id} could not be expired: {error}', ['id' => $orderId, 'error' => $e->getMessage(), 'exception' => $e]);
            }
        }

        // Long-running worker: do not let the identity map grow forever.
        $this->entityManager->clear();

        if ($expired > 0) {
            $this->logger->info('{count} pending order(s) expired, seats released.', ['count' => $expired]);
        }

        return $expired;
    }
}
