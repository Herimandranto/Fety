<?php

declare(strict_types=1);

namespace App\Dto\Order;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Body of POST /api/orders. Only WHAT the customer wants: prices, totals,
 * event and expiry are computed server-side, never trusted from the client.
 *
 *  - items: general admission lines ("3 × Fan zone")
 *  - seats: numbered seats picked on the plan (event seat ids from /seat_map)
 */
final class CreateOrderRequest
{
    /** @var list<OrderLine> */
    #[Assert\Count(max: 10)]
    #[Assert\Valid]
    public array $items = [];

    /** @var list<string> */
    #[Assert\Count(max: 20, maxMessage: 'Maximum {{ limit }} places par commande.')]
    #[Assert\All([new Assert\Uuid(message: 'Place inconnue.')])]
    #[Assert\Unique(message: 'Une même place est choisie deux fois.')]
    public array $seats = [];

    #[Assert\Length(max: 32)]
    public ?string $promoCode = null;

    #[Assert\Callback]
    public function validateNotEmpty(ExecutionContextInterface $context): void
    {
        if ([] === $this->items && [] === $this->seats) {
            $context->buildViolation('Le panier est vide.')->atPath('items')->addViolation();
        }
    }
}
