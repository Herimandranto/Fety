<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Order;
use App\Repository\EventSeatRepository;
use App\Repository\PromoCodeRepository;
use App\Repository\TicketTypeRepository;
use Symfony\Component\Workflow\Attribute\AsTransitionListener;
use Symfony\Component\Workflow\Event\TransitionEvent;

/**
 * An order leaving the "holding seats" states gives its seats and its promo
 * code use back. Runs inside OrderLifecycle's transaction: if the flush
 * fails, the release is rolled back too.
 */
final readonly class ReleaseHeldSeatsListener
{
    public function __construct(
        private TicketTypeRepository $ticketTypes,
        private EventSeatRepository $eventSeats,
        private PromoCodeRepository $promoCodes,
    ) {
    }

    /**
     * @param TransitionEvent<Order> $event
     */
    #[AsTransitionListener(workflow: 'order', transition: 'cancel')]
    #[AsTransitionListener(workflow: 'order', transition: 'expire')]
    #[AsTransitionListener(workflow: 'order', transition: 'refund')]
    public function __invoke(TransitionEvent $event): void
    {
        $order = $event->getSubject();

        foreach ($order->getItems() as $item) {
            $this->ticketTypes->release($item->getTicketType(), $item->getQuantity());
            foreach ($item->getTickets() as $ticket) {
                $ticket->cancel();
            }
        }
        // Numbered seats go back on sale (the cancelled tickets keep their seat label as history).
        $this->eventSeats->release($order);

        if (null !== $order->getPromoCode()) {
            $this->promoCodes->release($order->getPromoCode());
        }
    }
}
