<?php

declare(strict_types=1);

namespace App\Seating;

use ApiPlatform\Validator\Exception\ValidationException;
use App\Checkout\CheckoutViolation;
use App\Dto\Seating\SeatAssignment;
use App\Entity\Event;
use App\Entity\TicketType;
use App\Stats\StatsCacheInvalidator;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The organizer "paints" the venue plan of an event with seated ticket types:
 * each seat gets a ticket type (on sale at its price) or none (not on sale).
 *
 * Seats already held by an order keep their ticket type: a buyer's seat never
 * changes price or disappears. Seated quotas are then recomputed from the plan,
 * and the event must still fit in the venue. All in one transaction.
 */
final readonly class SeatingAssigner
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Connection $connection,
        private StatsCacheInvalidator $statsInvalidator,
    ) {
    }

    /**
     * @param list<SeatAssignment> $assignments
     *
     * @throws ValidationException 422 on an unknown seat or ticket type, a taken seat, or over capacity
     */
    public function assign(Event $event, array $assignments): void
    {
        $venue = $event->getVenue();
        \assert(null !== $venue);

        /** @var array<string, string|null> $wanted seat id => ticket type id (null = not on sale) */
        $wanted = [];
        foreach ($assignments as $assignment) {
            $wanted[strtolower($assignment->seat)] = null === $assignment->ticketType ? null : strtolower($assignment->ticketType);
        }
        if ([] === $wanted) {
            return;
        }

        $this->assertTicketTypesAreSeatedOfEvent($event, $wanted);
        $this->assertSeatsBelongToVenue($venue->getId()->toRfc4122(), array_keys($wanted));

        $eventId = $event->getId()->toRfc4122();
        $this->connection->beginTransaction();
        try {
            // Lock the existing event seats concerned: a concurrent checkout waits.
            $existing = $this->connection->fetchAllAssociativeIndexed(
                <<<'SQL'
                    SELECT es.seat_id, es.ticket_type_id, (es.order_item_id IS NOT NULL) AS taken,
                           vs.name || ' · Rang ' || s.row_label || ' · Siège ' || s.number AS label
                    FROM event_seats es JOIN seats s ON s.id = es.seat_id JOIN venue_sections vs ON vs.id = s.section_id
                    WHERE es.event_id = :event AND es.seat_id = ANY(CAST(:seats AS uuid[]))
                    FOR UPDATE OF es
                    SQL,
                ['event' => $eventId, 'seats' => self::pgArray(array_keys($wanted))],
            );

            $conflicts = [];
            foreach ($existing as $seatId => $row) {
                if ($row['taken'] && $row['ticket_type_id'] !== $wanted[$seatId]) {
                    $conflicts[] = (string) $row['label'];
                }
            }
            if ([] !== $conflicts) {
                throw CheckoutViolation::at('assignments', \sprintf('Places déjà réservées, leur tarif ne peut plus changer : %s.', implode(', ', \array_slice($conflicts, 0, 10))));
            }

            $removed = array_keys(array_filter($wanted, static fn (?string $tt): bool => null === $tt));
            if ([] !== $removed) {
                $this->connection->executeStatement(
                    'DELETE FROM event_seats WHERE event_id = :event AND seat_id = ANY(CAST(:seats AS uuid[])) AND order_item_id IS NULL',
                    ['event' => $eventId, 'seats' => self::pgArray($removed)],
                );
            }

            $assigned = array_filter($wanted, static fn (?string $tt): bool => null !== $tt);
            if ([] !== $assigned) {
                $this->connection->executeStatement(
                    <<<'SQL'
                        INSERT INTO event_seats (id, event_id, seat_id, ticket_type_id)
                        SELECT gen_random_uuid(), :event, seat, ticket_type
                        FROM unnest(CAST(:seats AS uuid[]), CAST(:types AS uuid[])) AS wanted(seat, ticket_type)
                        ON CONFLICT (event_id, seat_id) DO UPDATE SET ticket_type_id = EXCLUDED.ticket_type_id
                        WHERE event_seats.order_item_id IS NULL
                        SQL,
                    ['event' => $eventId, 'seats' => self::pgArray(array_keys($assigned)), 'types' => self::pgArray(array_values($assigned))],
                );
            }

            // Seated quota = seats painted with the ticket type (taken ones included).
            $this->connection->executeStatement(
                <<<'SQL'
                    UPDATE ticket_types tt
                    SET quota = (SELECT COUNT(*) FROM event_seats es WHERE es.ticket_type_id = tt.id), updated_at = NOW()
                    WHERE tt.event_id = :event AND tt.kind = 'seated'
                    SQL,
                ['event' => $eventId],
            );

            $total = (int) $this->connection->fetchOne('SELECT COALESCE(SUM(quota), 0) FROM ticket_types WHERE event_id = :event', ['event' => $eventId]);
            if ($total > $venue->getCapacity()) {
                throw CheckoutViolation::at('assignments', \sprintf('Le total des billets (%d) dépasserait la capacité de la salle (%d).', $total, $venue->getCapacity()));
            }

            $this->connection->commit();
        } catch (\Throwable $e) {
            $this->connection->rollBack();

            throw $e;
        }

        foreach ($event->getTicketTypes() as $ticketType) {
            $this->entityManager->refresh($ticketType);
        }
        $this->statsInvalidator->eventChanged($event);
    }

    /**
     * @param array<string, string|null> $wanted
     */
    private function assertTicketTypesAreSeatedOfEvent(Event $event, array $wanted): void
    {
        $seated = [];
        foreach ($event->getTicketTypes() as $ticketType) {
            if ($ticketType->isSeated()) {
                $seated[$ticketType->getId()->toRfc4122()] = $ticketType;
            }
        }

        foreach (array_unique(array_filter($wanted)) as $ticketTypeId) {
            if (!($seated[$ticketTypeId] ?? null) instanceof TicketType) {
                throw CheckoutViolation::at('assignments', 'Seuls les tarifs « places assises » de cet événement peuvent être placés sur le plan.');
            }
        }
    }

    /**
     * @param list<string> $seatIds
     */
    private function assertSeatsBelongToVenue(string $venueId, array $seatIds): void
    {
        $found = (int) $this->connection->fetchOne(
            <<<'SQL'
                SELECT COUNT(*) FROM seats s JOIN venue_sections vs ON vs.id = s.section_id
                WHERE vs.venue_id = :venue AND s.active AND s.id = ANY(CAST(:seats AS uuid[]))
                SQL,
            ['venue' => $venueId, 'seats' => self::pgArray($seatIds)],
        );

        if ($found !== \count($seatIds)) {
            throw CheckoutViolation::at('assignments', 'Certaines places n\'existent pas dans cette salle ou sont désactivées.');
        }
    }

    /**
     * PostgreSQL array literal, bound as one string and cast in SQL (::uuid[]).
     *
     * @param list<string> $values uuids, already validated
     */
    private static function pgArray(array $values): string
    {
        return '{'.implode(',', $values).'}';
    }
}
