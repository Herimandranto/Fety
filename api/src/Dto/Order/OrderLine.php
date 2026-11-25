<?php

declare(strict_types=1);

namespace App\Dto\Order;

use App\Entity\TicketType;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * One line of the cart: "2 × VIP". The ticket type is sent as an IRI
 * ("/api/ticket_types/0193…"), API Platform resolves it to the entity.
 */
final class OrderLine
{
    #[Assert\NotNull(message: 'Type de billet inconnu.')]
    public ?TicketType $ticketType = null;

    #[Assert\Range(min: 1, max: 20)]
    public int $quantity = 1;
}
