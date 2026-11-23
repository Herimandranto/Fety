<?php

declare(strict_types=1);

namespace App\Doctrine\Extension;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use App\Entity\PromoCode;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * An organizer only ever lists the promo codes of their own events.
 */
final readonly class PromoCodeOwnerExtension implements QueryCollectionExtensionInterface
{
    public function __construct(
        private Security $security,
    ) {
    }

    public function applyToCollection(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        if (PromoCode::class !== $resourceClass || $this->security->isGranted('ROLE_ADMIN')) {
            return;
        }

        $alias = $queryBuilder->getRootAliases()[0];
        $event = $queryNameGenerator->generateJoinAlias('event');
        $organizer = $queryNameGenerator->generateParameterName('organizer');

        $queryBuilder
            ->innerJoin(\sprintf('%s.event', $alias), $event)
            ->andWhere(\sprintf('%s.organizer = :%s', $event, $organizer))
            ->setParameter($organizer, $this->security->getUser());
    }
}
