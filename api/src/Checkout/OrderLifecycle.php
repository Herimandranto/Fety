<?php

declare(strict_types=1);

namespace App\Checkout;

use ApiPlatform\Validator\Exception\ValidationException;
use App\Entity\Order;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Applies "order" workflow transitions safely when several actors may race:
 * the customer cancels while the expiry job runs, a payment webhook arrives
 * at the very second the hold ends...
 *
 * Every transition runs in a transaction holding a row lock on the order
 * (SELECT … FOR UPDATE) and re-reads its status: the second actor waits,
 * then sees the new status and the transition is refused. Seats are thus
 * released exactly once (see ReleaseHeldSeatsListener).
 */
final readonly class OrderLifecycle
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        #[Target('order')]
        private WorkflowInterface $orderWorkflow,
        private ClockInterface $clock,
    ) {
    }

    /** Customer gives up a pending order: seats go back on sale right away. */
    public function cancel(Order $order): Order
    {
        $this->transition($order, 'cancel', function (Order $order): bool {
            if (!$this->orderWorkflow->can($order, 'cancel')) {
                throw new ValidationException(new ConstraintViolationList([new ConstraintViolation(\sprintf('Impossible d\'annuler une commande au statut « %s ».', $order->getStatus()->value), null, [], $order, 'status', null)]));
            }

            return true;
        });

        return $order;
    }

    /**
     * Called by the scheduler for each pending order past its hold time.
     *
     * @return bool false when the order changed in the meantime (paid, cancelled...)
     */
    public function expire(Uuid $orderId): bool
    {
        $order = $this->entityManager->find(Order::class, $orderId);
        if (null === $order) {
            return false;
        }

        return $this->transition($order, 'expire', fn (Order $order): bool => $this->orderWorkflow->can($order, 'expire')
            && $order->getExpiresAt() <= $this->clock->now());
    }

    /**
     * @param callable(Order): bool $shouldApply runs after the lock, on fresh data;
     *                                           returns false to skip silently, throws to refuse
     *
     * @return bool whether the transition was applied
     */
    private function transition(Order $order, string $transition, callable $shouldApply): bool
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            // refresh() with a lock: re-reads the row AND locks it until commit.
            // (find() with a lock would not reload an already managed entity.)
            $this->entityManager->refresh($order, LockMode::PESSIMISTIC_WRITE);

            $applied = $shouldApply($order);
            if ($applied) {
                $this->orderWorkflow->apply($order, $transition);
                $this->entityManager->flush();
            }

            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();

            throw $e;
        }

        return $applied;
    }
}
