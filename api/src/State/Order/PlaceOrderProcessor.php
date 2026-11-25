<?php

declare(strict_types=1);

namespace App\State\Order;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Checkout\OrderPlacer;
use App\Dto\Order\CreateOrderRequest;
use App\Entity\Order;
use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Lock\LockFactory;

/**
 * POST /api/orders.
 *
 * A per-customer lock serializes checkouts of the same account: a double
 * click (or two tabs) sends two requests, the second one gets a 409 instead
 * of creating a duplicate order. The lock lives in PostgreSQL (advisory lock),
 * so it holds across all PHP processes and servers.
 *
 * @implements ProcessorInterface<CreateOrderRequest, Order>
 */
final readonly class PlaceOrderProcessor implements ProcessorInterface
{
    public function __construct(
        private OrderPlacer $orderPlacer,
        private LockFactory $lockFactory,
        private Security $security,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Order
    {
        $customer = $this->security->getUser();
        \assert($customer instanceof User);

        $lock = $this->lockFactory->createLock('checkout.'.$customer->getId()->toRfc4122(), ttl: 30);
        if (!$lock->acquire()) { // non-blocking: fail fast rather than queue duplicates
            throw new ConflictHttpException('Une commande est déjà en cours de création pour ce compte.');
        }

        try {
            return $this->orderPlacer->place($customer, $data);
        } finally {
            $lock->release();
        }
    }
}
