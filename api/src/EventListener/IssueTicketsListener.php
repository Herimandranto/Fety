<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Order;
use Symfony\Component\Workflow\Attribute\AsTransitionListener;
use Symfony\Component\Workflow\Event\TransitionEvent;

/**
 * Paid order → one Ticket (unique QR code) per seat. Whatever the payment
 * path (free order, Stripe webhook, fake provider), tickets come from here.
 */
final class IssueTicketsListener
{
    /**
     * @param TransitionEvent<Order> $event
     */
    #[AsTransitionListener(workflow: 'order', transition: 'pay')]
    public function __invoke(TransitionEvent $event): void
    {
        foreach ($event->getSubject()->getItems() as $item) {
            $item->issueTickets();
        }
    }
}
