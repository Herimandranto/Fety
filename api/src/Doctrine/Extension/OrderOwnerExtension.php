<?php

declare(strict_types=1);

namespace App\Doctrine\Extension;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use App\Entity\Order;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * GET /api/me/orders: the connected user's orders only — even for an admin,
 * "me" means me. Items and event are fetched in the same query (no N+1).
 */
final readonly class OrderOwnerExtension implements QueryCollectionExtensionInterface
{
    public const string MY_ORDERS = 'me_orders';

    public function __construct(
        private Security $security,
    ) {
    }

    public function applyToCollection(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        if (Order::class !== $resourceClass || self::MY_ORDERS !== $operation?->getName()) {
            return;
        }

        $alias = $queryBuilder->getRootAliases()[0];
        $customer = $queryNameGenerator->generateParameterName('customer');

        $queryBuilder
            ->andWhere(\sprintf('%s.customer = :%s', $alias, $customer))
            ->setParameter($customer, $this->security->getUser());
    }
}
