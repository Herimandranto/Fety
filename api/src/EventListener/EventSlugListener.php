<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Event;
use App\Repository\EventRepository;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Events;
use Symfony\Component\String\Slugger\SluggerInterface;

/**
 * Generates a unique, URL-friendly slug the first time an event is saved:
 * "Festival Donia 2026" → "festival-donia-2026" (then "-2", "-3"... on collision).
 */
#[AsEntityListener(event: Events::prePersist, entity: Event::class)]
final readonly class EventSlugListener
{
    public function __construct(
        private SluggerInterface $slugger,
        private EventRepository $events,
    ) {
    }

    public function prePersist(Event $event): void
    {
        if ('' !== $event->getSlug()) {
            return;
        }

        $base = $this->slugger->slug($event->getTitle())->lower()->truncate(170, '', false)->toString();
        $slug = $base;
        for ($i = 2; $this->events->slugExists($slug); ++$i) {
            $slug = $base.'-'.$i;
        }

        $event->setSlug($slug);
    }
}
