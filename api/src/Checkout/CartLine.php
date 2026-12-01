<?php

declare(strict_types=1);

namespace App\Checkout;

use App\Entity\EventSeat;
use App\Entity\TicketType;

/**
 * One line of the cart being placed: a ticket type, how many, and for seated
 * ticket types the picked seats. $path locates errors in the request body.
 *
 * @internal used by OrderPlacer only
 */
final class CartLine
{
    /** @var list<EventSeat> */
    public array $seats = [];

    public function __construct(
        public readonly TicketType $ticketType,
        public int $quantity,
        public readonly string $path,
    ) {
    }

    public function quantityPath(): string
    {
        return 'seats' === $this->path ? 'seats' : $this->path.'.quantity';
    }

    public function ticketTypePath(): string
    {
        return 'seats' === $this->path ? 'seats' : $this->path.'.ticketType';
    }
}
