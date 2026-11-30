<?php

declare(strict_types=1);

namespace App\Stats;

/** Entries scanned during a 15-minute slot starting at $startsAt (UTC). */
final readonly class CheckInSlot
{
    public function __construct(
        public \DateTimeImmutable $startsAt,
        public int $entries,
    ) {
    }
}
