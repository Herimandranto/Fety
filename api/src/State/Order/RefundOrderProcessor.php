<?php

declare(strict_types=1);

namespace App\State\Order;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Checkout\OrderLifecycle;
use App\Entity\Order;

/**
 * POST /api/orders/{id}/refund (organizer of the event or admin).
 *
 * @implements ProcessorInterface<Order, Order>
 */
final readonly class RefundOrderProcessor implements ProcessorInterface
{
    public function __construct(
        private OrderLifecycle $lifecycle,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Order
    {
        return $this->lifecycle->refund($data);
    }
}
