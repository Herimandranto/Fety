<?php

declare(strict_types=1);

namespace App\ApiResource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use App\State\Stats\EventStatsProvider;
use App\Stats\Attendance;
use App\Stats\SalesFigures;

/**
 * Read model of an event's back-office dashboard. Not an entity: computed
 * with aggregated SQL (App\Stats\StatsQueries), never written.
 */
#[ApiResource(
    shortName: 'EventStats',
    operations: [
        new Get(
            uriTemplate: '/organizer/events/{id}/stats',
            description: 'Tableau de bord d\'un événement : ventes, chiffre d\'affaires, remplissage, ventes par jour et entrées en direct.',
            // Fine-grained check (EVENT_MANAGE) in the provider, on the loaded event.
            security: "is_granted('ROLE_ORGANIZER')",
            provider: EventStatsProvider::class,
        ),
    ],
)]
final readonly class EventStats
{
    public function __construct(
        /** The event id. */
        #[ApiProperty(identifier: true)]
        public string $id,
        public string $title,
        public string $status,
        public \DateTimeImmutable $startsAt,
        public string $timezone,
        public string $currency,
        // Nested value objects: no blank-node @id in JSON-LD.
        #[ApiProperty(genId: false)]
        public SalesFigures $sales,
        #[ApiProperty(genId: false)]
        public Attendance $attendance,
    ) {
    }
}
