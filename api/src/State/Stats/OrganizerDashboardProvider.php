<?php

declare(strict_types=1);

namespace App\State\Stats;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\OrganizerDashboard;
use App\Entity\User;
use App\Stats\StatsCache;
use App\Stats\StatsQueries;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * @implements ProviderInterface<OrganizerDashboard>
 */
final readonly class OrganizerDashboardProvider implements ProviderInterface
{
    public function __construct(
        private Security $security,
        private StatsQueries $queries,
        private StatsCache $cache,
        private ClockInterface $clock,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): OrganizerDashboard
    {
        $organizer = $this->security->getUser();
        if (!$organizer instanceof User) {
            throw new AccessDeniedException();
        }

        $organizerId = $organizer->getId()->toRfc4122();

        return $this->cache->get(
            'organizer-overview-'.$organizerId,
            [StatsCache::organizerTag($organizerId)],
            function () use ($organizer): OrganizerDashboard {
                $overview = $this->queries->organizerOverview($organizer);

                return new OrganizerDashboard(
                    eventsByStatus: $overview['eventsByStatus'],
                    ticketsSold: $overview['ticketsSold'],
                    revenue: $overview['revenue'],
                    upcomingEvents: $overview['upcomingEvents'],
                    computedAt: $this->clock->now(),
                );
            },
        );
    }
}
