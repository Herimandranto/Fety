<?php

declare(strict_types=1);

namespace App\Doctrine\Extension;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use App\Entity\Ticket;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * GET /api/me/tickets: tickets of the connected user's orders.
 */
final readonly class TicketOwnerExtension implements QueryCollectionExtensionInterface
{
    public const string MY_TICKETS = 'me_tickets';

    public function __construct(
        private Security $security,
    ) {
    }

    public function applyToCollection(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        if (Ticket::class !== $resourceClass || self::MY_TICKETS !== $operation?->getName()) {
            return;
        }

        $alias = $queryBuilder->getRootAliases()[0];
        $item = $queryNameGenerator->generateJoinAlias('item');
        $order = $queryNameGenerator->generateJoinAlias('order');
        $customer = $queryNameGenerator->generateParameterName('customer');

        $queryBuilder
            ->innerJoin(\sprintf('%s.orderItem', $alias), $item)
            ->innerJoin(\sprintf('%s.order', $item), $order)
            ->andWhere(\sprintf('%s.customer = :%s', $order, $customer))
            ->setParameter($customer, $this->security->getUser());
    }
}
