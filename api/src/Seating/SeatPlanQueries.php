<?php

declare(strict_types=1);

namespace App\Seating;

use App\Entity\Event;
use App\Entity\TicketType;
use App\Entity\Venue;
use Doctrine\DBAL\Connection;

/**
 * Seat plans as plain arrays, in one SQL query (a venue can hold thousands of
 * seats: no entity hydration).
 *
 *  - venuePlan():    the physical plan (admin editor)
 *  - eventSeatMap(): the same plan with, for one event, the ticket type of each
 *                    seat and whether it is taken (organizer editor, buyers)
 */
final readonly class SeatPlanQueries
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function venuePlan(Venue $venue): array
    {
        return [
            'venue' => $this->venueSummary($venue),
            'sections' => $this->sections($venue, null),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function eventSeatMap(Event $event): array
    {
        $venue = $event->getVenue();
        \assert(null !== $venue);

        $ticketTypes = array_values(array_filter(
            $event->getTicketTypes()->toArray(),
            static fn (TicketType $tt): bool => $tt->isSeated(),
        ));

        return [
            'venue' => $this->venueSummary($venue),
            'currency' => $event->getCurrency(),
            'ticketTypes' => array_map(static fn (TicketType $tt): array => [
                'id' => $tt->getId()->toRfc4122(),
                'name' => $tt->getName(),
                'priceCents' => $tt->getPriceCents(),
                'color' => $tt->getCategory()?->getColor(),
                'maxPerOrder' => $tt->getMaxPerOrder(),
                'remaining' => $tt->getRemaining(),
                'available' => $tt->isAvailable(),
            ], $ticketTypes),
            'sections' => $this->sections($venue, $event),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function venueSummary(Venue $venue): array
    {
        return [
            'id' => $venue->getId()->toRfc4122(),
            'name' => $venue->getName(),
            'stageLabel' => $venue->getStageLabel(),
            'capacity' => $venue->getCapacity(),
        ];
    }

    /**
     * Blocks → rows → seats. For an event, each seat also carries its event seat
     * id (what a buyer sends), its ticket type and whether it is taken.
     *
     * @return list<array<string, mixed>>
     */
    private function sections(Venue $venue, ?Event $event): array
    {
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT vs.id AS section_id, vs.name, vs.color, vs.position, vs.origin_x, vs.origin_y, vs.first_row, vs.row_count, vs.seats_per_row,
                       s.id AS seat_id, s.row_label, s.row_index, s.number, s.active,
                       es.id AS event_seat_id, es.ticket_type_id, (es.order_item_id IS NOT NULL) AS taken
                FROM venue_sections vs
                JOIN seats s ON s.section_id = vs.id
                LEFT JOIN event_seats es ON es.seat_id = s.id AND es.event_id = :event
                WHERE vs.venue_id = :venue
                ORDER BY vs.position, vs.name, vs.id, s.row_index, s.number
                SQL,
            [
                'venue' => $venue->getId()->toRfc4122(),
                // No event: a uuid matching nothing keeps one single query.
                'event' => $event?->getId()->toRfc4122() ?? '00000000-0000-0000-0000-000000000000',
            ],
        );

        $sections = [];
        foreach ($rows as $row) {
            $id = (string) $row['section_id'];
            $sections[$id] ??= [
                'id' => $id,
                'name' => $row['name'],
                'color' => $row['color'],
                'position' => (int) $row['position'],
                'originX' => (int) $row['origin_x'],
                'originY' => (int) $row['origin_y'],
                'firstRow' => $row['first_row'],
                'rowCount' => (int) $row['row_count'],
                'seatsPerRow' => (int) $row['seats_per_row'],
                'rows' => [],
            ];

            $rowIndex = (int) $row['row_index'];
            $sections[$id]['rows'][$rowIndex] ??= ['label' => $row['row_label'], 'index' => $rowIndex, 'seats' => []];

            $seat = ['id' => (string) $row['seat_id'], 'number' => (int) $row['number'], 'active' => (bool) $row['active']];
            if (null !== $event) {
                $seat['eventSeatId'] = $row['event_seat_id'];
                $seat['ticketTypeId'] = $row['ticket_type_id'];
                $seat['taken'] = (bool) $row['taken'];
            }
            $sections[$id]['rows'][$rowIndex]['seats'][] = $seat;
        }

        return array_values(array_map(static function (array $section): array {
            $section['rows'] = array_values($section['rows']);

            return $section;
        }, $sections));
    }
}
