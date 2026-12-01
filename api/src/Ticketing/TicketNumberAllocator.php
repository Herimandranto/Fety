<?php

declare(strict_types=1);

namespace App\Ticketing;

use App\Entity\Event;
use Doctrine\DBAL\Connection;

/**
 * Hands out sequential ticket numbers per event.
 *
 * One atomic UPDATE … RETURNING on the event row: concurrent payments for the
 * same event wait on that row lock and get consecutive, distinct ranges. Called
 * inside the transaction that issues the tickets, so a rollback gives the
 * numbers back too (no gap, no duplicate).
 */
final readonly class TicketNumberAllocator
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * Reserves $count numbers and returns the first one.
     */
    public function allocate(Event $event, int $count): int
    {
        if ($count < 1) {
            throw new \InvalidArgumentException('At least one ticket number must be allocated.');
        }

        $last = $this->connection->fetchOne(
            'UPDATE events SET last_ticket_number = last_ticket_number + :count WHERE id = :id RETURNING last_ticket_number',
            ['count' => $count, 'id' => $event->getId()->toRfc4122()],
        );
        if (false === $last) {
            throw new \LogicException(\sprintf('Event %s not found while allocating ticket numbers.', $event->getId()->toRfc4122()));
        }

        return (int) $last - $count + 1;
    }
}
