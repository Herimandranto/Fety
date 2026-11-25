<?php

declare(strict_types=1);

namespace App\Dto\Order;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/orders. Only WHAT the customer wants: prices, totals,
 * event and expiry are computed server-side, never trusted from the client.
 */
final class CreateOrderRequest
{
    /** @var list<OrderLine> */
    #[Assert\Count(min: 1, max: 10, minMessage: 'Le panier est vide.')]
    #[Assert\Valid]
    public array $items = [];

    #[Assert\Length(max: 32)]
    public ?string $promoCode = null;
}
