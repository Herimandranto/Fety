<?php

declare(strict_types=1);

namespace App\ApiResource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use App\State\Stats\OrganizerDashboardProvider;
use App\Stats\RevenueByCurrency;
use App\Stats\UpcomingEvent;

/**
 * Home of the organizer back-office: totals over all their events.
 * Like /me, no id in the URL: always the connected organizer's figures.
 */
#[ApiResource(
    shortName: 'OrganizerDashboard',
    operations: [
        new Get(
            uriTemplate: '/organizer/stats',
            description: 'Synthèse de l\'organisateur connecté : événements par statut, billets vendus, chiffre d\'affaires par devise, prochains événements.',
            security: "is_granted('ROLE_ORGANIZER')",
            provider: OrganizerDashboardProvider::class,
        ),
    ],
)]
final readonly class OrganizerDashboard
{
    public function __construct(
        /** @var array<string, int> number of events per status (all statuses present) */
        public array $eventsByStatus,
        public int $ticketsSold,
        /** @var list<RevenueByCurrency> */
        #[ApiProperty(genId: false)]
        public array $revenue,
        /** @var list<UpcomingEvent> the next 5 published events */
        #[ApiProperty(genId: false)]
        public array $upcomingEvents,
        public \DateTimeImmutable $computedAt,
    ) {
    }
}
