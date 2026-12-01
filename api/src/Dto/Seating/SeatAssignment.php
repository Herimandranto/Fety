<?php

declare(strict_types=1);

namespace App\Dto\Seating;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * One seat of the plan and the seated ticket type it is sold at (null: not on sale).
 */
final class SeatAssignment
{
    #[Assert\NotBlank]
    #[Assert\Uuid]
    public string $seat = '';

    #[Assert\Uuid]
    public ?string $ticketType = null;
}
