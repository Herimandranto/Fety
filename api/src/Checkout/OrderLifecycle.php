<?php

declare(strict_types=1);

namespace App\Checkout;

use ApiPlatform\Validator\Exception\ValidationException;
use App\Entity\Order;
use App\Enum\PaymentOutcome;
use App\Message\RefundPayment;
use App\Payment\PaymentNotification;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Applies "order" workflow transitions safely when several actors may race:
 * the customer cancels while the expiry job runs, a payment webhook arrives
 * at the very second the hold ends...
 *
 * Every change runs in a transaction holding a row lock on the order
 * (SELECT … FOR UPDATE) and re-reads its status: the second actor waits,
 * then sees the new status and acts accordingly. Seats are thus released
 * exactly once (see ReleaseHeldSeatsListener) and an order is paid once.
 */
final readonly class OrderLifecycle
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        #[Target('order')]
        private WorkflowInterface $orderWorkflow,
        private ClockInterface $clock,
        private MessageBusInterface $bus,
    ) {
    }

    /** Customer gives up a pending order: seats go back on sale right away. */
    public function cancel(Order $order): Order
    {
        return $this->locked($order, function (Order $order): Order {
            $this->applyOrRefuse($order, 'cancel', 'Impossible d\'annuler une commande au statut « %s ».');

            return $order;
        });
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

        return $this->locked($order, function (Order $order): bool {
            if (!$this->orderWorkflow->can($order, 'expire') || $order->getExpiresAt() > $this->clock->now()) {
                return false;
            }
            $this->orderWorkflow->apply($order, 'expire');

            return true;
        });
    }

    /**
     * The provider says the order was paid. Decides what that payment means:
     * normally the order becomes paid (tickets issued); if it can no longer
     * be paid — expired, cancelled, already paid by another checkout page,
     * wrong amount — the money must go back (refund queued here).
     *
     * A pending order past its hold time is still accepted: until the expiry
     * job has run, its seats are still held.
     */
    public function confirmPayment(PaymentNotification $payment): PaymentOutcome
    {
        $order = $this->entityManager->find(Order::class, $payment->orderId);
        if (null === $order) {
            return PaymentOutcome::UnknownOrder;
        }

        $outcome = $this->locked($order, function (Order $order) use ($payment): PaymentOutcome {
            if (null !== $order->getPaidAt()) {
                return $order->getPaymentReference() === $payment->paymentReference
                    ? PaymentOutcome::AlreadyPaid
                    : PaymentOutcome::DuplicateRefunded;
            }
            if (!$this->orderWorkflow->can($order, 'pay')) {
                return PaymentOutcome::LateRefunded;
            }
            if ($payment->amountCents !== $order->getTotalCents() || $payment->currency !== $order->getCurrency()) {
                return PaymentOutcome::MismatchRefunded;
            }

            $order->markPaid($payment->provider, $payment->paymentReference, $this->clock->now());
            $this->orderWorkflow->apply($order, 'pay');

            return PaymentOutcome::Paid;
        });

        if ($outcome->needsRefund()) {
            $this->bus->dispatch(new RefundPayment($payment->provider, $payment->paymentReference, $payment->amountCents, 'refund-'.$payment->paymentReference, $payment->currency));
        }

        return $outcome;
    }

    /**
     * Organizer/admin refunds a paid order (or the event was cancelled):
     * tickets are voided, seats go back on sale, the money transfer is queued
     * in the same transaction — it will happen, with retries, or nothing does.
     */
    public function refund(Order $order): Order
    {
        return $this->locked($order, function (Order $order): Order {
            $this->applyOrRefuse($order, 'refund', 'Impossible de rembourser une commande au statut « %s ».');

            $reference = $order->getPaymentReference();
            $provider = $order->getPaymentProvider();
            if (null !== $reference && null !== $provider && !$order->isFree()) {
                $this->bus->dispatch(new RefundPayment($provider, $reference, $order->getTotalCents(), 'refund-'.$reference, $order->getCurrency()));
            }

            return $order;
        });
    }

    private function applyOrRefuse(Order $order, string $transition, string $message): void
    {
        if (!$this->orderWorkflow->can($order, $transition)) {
            throw new ValidationException(new ConstraintViolationList([new ConstraintViolation(\sprintf($message, $order->getStatus()->value), null, [], $order, 'status', null)]));
        }

        $this->orderWorkflow->apply($order, $transition);
    }

    /**
     * Runs $work on a freshly re-read, row-locked order, in a transaction,
     * and flushes. The lock is held until commit.
     *
     * @template T
     *
     * @param callable(Order): T $work
     *
     * @return T
     */
    private function locked(Order $order, callable $work): mixed
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            // refresh() with a lock: re-reads the row AND locks it until commit.
            // (find() with a lock would not reload an already managed entity.)
            $this->entityManager->refresh($order, LockMode::PESSIMISTIC_WRITE);

            $result = $work($order);

            $this->entityManager->flush();
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();

            throw $e;
        }

        return $result;
    }
}
