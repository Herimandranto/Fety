<?php

declare(strict_types=1);

namespace App\State\Order;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Checkout\OrderLifecycle;
use App\Entity\Order;

/**
 * POST /api/orders/{id}/cancel: the customer gives up before paying.
 *
 * @implements ProcessorInterface<Order, Order>
 */
final readonly class CancelOrderProcessor implements ProcessorInterface
{
    public function __construct(
        private OrderLifecycle $lifecycle,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Order
    {
        return $this->lifecycle->cancel($data);
    }
}
