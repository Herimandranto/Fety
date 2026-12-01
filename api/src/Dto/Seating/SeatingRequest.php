<?php

declare(strict_types=1);

namespace App\Dto\Seating;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/events/{id}/seating: the seats to (re)assign. Seats not
 * listed keep their current ticket type.
 */
final class SeatingRequest
{
    /** @var list<SeatAssignment> */
    #[Assert\Count(min: 1, max: 20000)]
    #[Assert\Valid]
    public array $assignments = [];
}
