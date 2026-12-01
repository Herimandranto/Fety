<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Order;
use App\Ticketing\TicketNumberAllocator;
use Symfony\Component\Workflow\Attribute\AsTransitionListener;
use Symfony\Component\Workflow\Event\TransitionEvent;

/**
 * Paid order → one Ticket (unique QR code, sequential number within the event)
 * per seat. Whatever the payment path (free order, Stripe webhook, fake
 * provider), tickets come from here, inside the transaction of the payment.
 */
final readonly class IssueTicketsListener
{
    public function __construct(
        private TicketNumberAllocator $numbers,
    ) {
    }

    /**
     * @param TransitionEvent<Order> $event
     */
    #[AsTransitionListener(workflow: 'order', transition: 'pay')]
    public function __invoke(TransitionEvent $event): void
    {
        $order = $event->getSubject();

        $missing = 0;
        foreach ($order->getItems() as $item) {
            $missing += $item->getMissingTicketCount();
        }
        if (0 === $missing) {
            return;
        }

        $next = $this->numbers->allocate($order->getEvent(), $missing);
        foreach ($order->getItems() as $item) {
            $next = $item->issueTickets($next);
        }
    }
}
