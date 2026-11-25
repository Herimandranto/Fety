<?php

declare(strict_types=1);

namespace App\Ticketing;

use App\Entity\Event;
use App\Entity\Ticket;
use App\Entity\User;
use App\Enum\TicketStatus;
use App\Repository\TicketRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Admission control: first try to admit (atomic), then, if refused,
 * explain why so the staff knows whether to call security or a manager.
 */
final readonly class TicketScanner
{
    public function __construct(
        private TicketRepository $tickets,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array{ScanResult, Ticket|null}
     */
    public function scan(string $code, Event $event, User $staff): array
    {
        $admitted = $this->tickets->admit($code, $event, $staff, $this->clock->now());

        $ticket = $this->tickets->findOneByCode($code);
        if (null !== $ticket) {
            // admit() is a DQL UPDATE: an already loaded entity would be stale.
            $this->entityManager->refresh($ticket);
        }

        $result = match (true) {
            $admitted => ScanResult::Admitted,
            null === $ticket => ScanResult::Unknown,
            $ticket->getEvent() !== $event => ScanResult::WrongEvent,
            TicketStatus::Used === $ticket->getStatus() => ScanResult::AlreadyUsed,
            default => ScanResult::Cancelled,
        };

        // Do not reveal details of another event's ticket.
        return [$result, ScanResult::WrongEvent === $result ? null : $ticket];
    }
}
