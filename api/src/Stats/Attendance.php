<?php

declare(strict_types=1);

namespace App\Stats;

use ApiPlatform\Metadata\ApiProperty;

/**
 * Door figures. Never cached: during the event the organizer watches them
 * live, and one indexed query (tickets.event_id, status) is cheap.
 */
final readonly class Attendance
{
    public function __construct(
        /** Valid + used tickets (cancelled ones excluded). */
        public int $ticketsIssued,
        public int $checkedIn,
        public int $notYetArrived,
        public float $checkInRate,
        public ?\DateTimeImmutable $lastCheckInAt,
        /** @var list<CheckInSlot> */
        #[ApiProperty(genId: false)]
        public array $checkInsBySlot,
    ) {
    }
}
