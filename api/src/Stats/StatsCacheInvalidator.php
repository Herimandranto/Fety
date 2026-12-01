<?php

declare(strict_types=1);

namespace App\Stats;

use App\Entity\Event;
use App\Entity\Order;
use App\Entity\TicketType;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Keeps the stats cache honest.
 *
 * 1. Collect: every persisted/updated/removed Order, TicketType or Event
 *    marks its event's and its organizer's tags as dirty.
 * 2. Invalidate LATER, once the work is committed: before the HTTP response
 *    is sent, after a worker handled a message (InvalidateStatsMiddleware), at
 *    the end of a console command.
 *
 * Why not invalidate in the Doctrine listener directly? Orders change inside
 * explicit transactions (OrderLifecycle). Invalidating before COMMIT leaves
 * a window where a concurrent dashboard request recomputes the figures from
 * the OLD rows and caches them again, until the next order. Invalidating
 * after commit closes it.
 */
#[AsDoctrineListener(event: Events::postPersist)]
#[AsDoctrineListener(event: Events::postUpdate)]
#[AsDoctrineListener(event: Events::postRemove)]
final class StatsCacheInvalidator implements ResetInterface
{
    /** @var array<string, true> */
    private array $dirtyTags = [];

    public function __construct(
        private readonly StatsCache $cache,
    ) {
    }

    public function postPersist(PostPersistEventArgs $args): void
    {
        $this->track($args->getObject());
    }

    public function postUpdate(PostUpdateEventArgs $args): void
    {
        $this->track($args->getObject());
    }

    public function postRemove(PostRemoveEventArgs $args): void
    {
        $this->track($args->getObject());
    }

    /** For changes made in plain SQL, which fire no Doctrine event (e.g. seated quotas). */
    public function eventChanged(Event $event): void
    {
        $this->track($event);
    }

    #[AsEventListener(KernelEvents::RESPONSE, priority: -1024)]
    #[AsEventListener(ConsoleEvents::TERMINATE)]
    public function flush(): void
    {
        if ([] === $this->dirtyTags) {
            return;
        }

        $tags = array_keys($this->dirtyTags);
        $this->dirtyTags = [];
        $this->cache->invalidate($tags);
    }

    /** Between two requests of a long-running worker (FrankenPHP worker mode). */
    public function reset(): void
    {
        $this->dirtyTags = [];
    }

    private function track(object $entity): void
    {
        $event = match (true) {
            $entity instanceof Order => $entity->getEvent(),
            $entity instanceof TicketType => $entity->getEvent(),
            $entity instanceof Event => $entity,
            default => null,
        };

        if (null === $event) {
            return;
        }

        // getId() on a Doctrine proxy does not trigger a query.
        $this->dirtyTags[StatsCache::eventTag($event->getId()->toRfc4122())] = true;
        if (null !== $organizer = $event->getOrganizer()) {
            $this->dirtyTags[StatsCache::organizerTag($organizer->getId()->toRfc4122())] = true;
        }
    }
}
