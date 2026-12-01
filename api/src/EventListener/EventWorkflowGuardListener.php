<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Event;
use Psr\Clock\ClockInterface;
use Symfony\Component\Workflow\Attribute\AsGuardListener;
use Symfony\Component\Workflow\Event\GuardEvent;
use Symfony\Component\Workflow\TransitionBlocker;

/**
 * Business rules of the "event_publishing" workflow. Every failed rule adds a
 * blocker: the API returns all of them at once instead of the first one only.
 */
final readonly class EventWorkflowGuardListener
{
    public function __construct(
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param GuardEvent<Event> $guardEvent
     */
    #[AsGuardListener(workflow: 'event_publishing', transition: 'publish')]
    public function guardPublish(GuardEvent $guardEvent): void
    {
        $event = $guardEvent->getSubject();

        if ($event->getTicketTypes()->isEmpty()) {
            $guardEvent->addTransitionBlocker(new TransitionBlocker('Ajoutez au moins un type de billet avant de publier.', 'no_ticket_type'));
        }

        foreach ($event->getTicketTypes() as $ticketType) {
            if ($ticketType->isSeated() && 0 === $ticketType->getQuota()) {
                $guardEvent->addTransitionBlocker(new TransitionBlocker(
                    \sprintf('Placez le tarif « %s » sur le plan de salle (aucune place attribuée).', $ticketType->getName()),
                    'seated_without_seats',
                ));
            }
        }

        if ($event->hasStarted($this->clock->now())) {
            $guardEvent->addTransitionBlocker(new TransitionBlocker('Impossible de publier un événement déjà commencé.', 'already_started'));
        }

        $capacity = $event->getVenue()?->getCapacity() ?? 0;
        if ($event->getTotalQuota() > $capacity) {
            $guardEvent->addTransitionBlocker(new TransitionBlocker(
                \sprintf('Le total des billets (%d) dépasse la capacité de la salle (%d).', $event->getTotalQuota(), $capacity),
                'over_capacity',
            ));
        }
    }

    /**
     * @param GuardEvent<Event> $guardEvent
     */
    #[AsGuardListener(workflow: 'event_publishing', transition: 'cancel')]
    public function guardCancel(GuardEvent $guardEvent): void
    {
        $event = $guardEvent->getSubject();

        if (null !== $event->getEndsAt() && $event->getEndsAt() < $this->clock->now()) {
            $guardEvent->addTransitionBlocker(new TransitionBlocker('Un événement terminé ne peut plus être annulé.', 'already_ended'));
        }
    }
}
