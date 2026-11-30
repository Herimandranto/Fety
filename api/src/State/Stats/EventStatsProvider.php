<?php

declare(strict_types=1);

namespace App\State\Stats;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\EventStats;
use App\Repository\EventRepository;
use App\Security\Voter\EventVoter;
use App\Stats\SalesFigures;
use App\Stats\StatsCache;
use App\Stats\StatsQueries;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Uid\Uuid;

/**
 * Sales figures come from the cache (invalidated on every order change);
 * attendance is always read live.
 *
 * @implements ProviderInterface<EventStats>
 */
final readonly class EventStatsProvider implements ProviderInterface
{
    public function __construct(
        private EventRepository $events,
        private Security $security,
        private StatsQueries $queries,
        private StatsCache $cache,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): EventStats
    {
        $id = (string) ($uriVariables['id'] ?? '');
        $event = Uuid::isValid($id) ? $this->events->find(Uuid::fromString($id)) : null;
        if (null === $event) {
            throw new NotFoundHttpException('Événement introuvable.');
        }

        if (!$this->security->isGranted(EventVoter::MANAGE, $event)) {
            throw new AccessDeniedException();
        }

        $eventId = $event->getId()->toRfc4122();
        $tags = [StatsCache::eventTag($eventId)];
        if (null !== $organizer = $event->getOrganizer()) {
            $tags[] = StatsCache::organizerTag($organizer->getId()->toRfc4122());
        }

        /** @var SalesFigures $sales */
        $sales = $this->cache->get('event-sales-'.$eventId, $tags, fn (): SalesFigures => $this->queries->salesFigures($event));

        return new EventStats(
            id: $eventId,
            title: $event->getTitle(),
            status: $event->getStatus()->value,
            startsAt: $event->getStartsAt() ?? throw new \LogicException('Event without start date.'),
            timezone: $event->getTimezone(),
            currency: $event->getCurrency(),
            sales: $sales,
            attendance: $this->queries->attendance($event),
        );
    }
}
