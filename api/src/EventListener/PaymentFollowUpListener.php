<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Event;
use App\Entity\Order;
use App\Message\CancelCheckoutSession;
use App\Message\SendOrderConfirmation;
use App\Message\SettleCancelledEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Workflow\Attribute\AsTransitionListener;
use Symfony\Component\Workflow\Event\TransitionEvent;

/**
 * Payment side effects of workflow transitions, queued (async transport,
 * same database transaction as the transition itself).
 */
final readonly class PaymentFollowUpListener
{
    public function __construct(
        private MessageBusInterface $bus,
    ) {
    }

    /**
     * Paid (or free) order: tickets by e-mail. Queued in the payment's
     * transaction: no e-mail for a payment that was rolled back.
     *
     * @param TransitionEvent<Order> $event
     */
    #[AsTransitionListener(workflow: 'order', transition: 'pay')]
    public function sendTickets(TransitionEvent $event): void
    {
        $this->bus->dispatch(new SendOrderConfirmation($event->getSubject()->getId()));
    }

    /**
     * An unpaid order is closed: its payment page must not be paid any more.
     *
     * @param TransitionEvent<Order> $event
     */
    #[AsTransitionListener(workflow: 'order', transition: 'cancel')]
    #[AsTransitionListener(workflow: 'order', transition: 'expire')]
    public function closeCheckout(TransitionEvent $event): void
    {
        $order = $event->getSubject();
        $provider = $order->getPaymentProvider();
        $checkoutReference = $order->getPaymentReference();

        if (null !== $provider && null !== $checkoutReference && null === $order->getPaidAt()) {
            $this->bus->dispatch(new CancelCheckoutSession($provider, $checkoutReference));
        }
    }

    /**
     * @param TransitionEvent<Event> $event
     */
    #[AsTransitionListener(workflow: 'event_publishing', transition: 'cancel')]
    public function settleCancelledEvent(TransitionEvent $event): void
    {
        $this->bus->dispatch(new SettleCancelledEvent($event->getSubject()->getId()));
    }
}
