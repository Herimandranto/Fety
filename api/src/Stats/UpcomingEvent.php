<?php

declare(strict_types=1);

namespace App\Stats;

final readonly class UpcomingEvent
{
    public function __construct(
        public string $id,
        public string $title,
        public \DateTimeImmutable $startsAt,
        public int $capacity,
        public int $sold,
        public float $fillRate,
    ) {
    }
}
