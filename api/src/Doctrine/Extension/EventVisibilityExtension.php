<?php

declare(strict_types=1);

namespace App\Doctrine\Extension;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Extension\QueryItemExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use App\Entity\Event;
use App\Entity\User;
use App\Enum\EventStatus;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Adds WHERE clauses to every event query built by API Platform:
 *
 *  - public catalog (GET /api/events): published events that are not over;
 *  - organizer back-office (GET /api/organizer/events): the organizer's own events, any status;
 *  - single event (GET/PATCH /api/events/{id}): a draft is invisible (404, not 403:
 *    its existence is not revealed) to everyone except its organizer and admins.
 */
final readonly class EventVisibilityExtension implements QueryCollectionExtensionInterface, QueryItemExtensionInterface
{
    public const string ORGANIZER_COLLECTION = 'organizer_events';

    public function __construct(
        private Security $security,
        private ClockInterface $clock,
    ) {
    }

    public function applyToCollection(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        if (Event::class !== $resourceClass) {
            return;
        }

        $alias = $queryBuilder->getRootAliases()[0];

        if (self::ORGANIZER_COLLECTION === $operation?->getName()) {
            if (!$this->security->isGranted('ROLE_ADMIN')) {
                $organizer = $queryNameGenerator->generateParameterName('organizer');
                $queryBuilder->andWhere(\sprintf('%s.organizer = :%s', $alias, $organizer))
                    ->setParameter($organizer, $this->security->getUser());
            }

            return;
        }

        // Public catalog: published events not over yet.
        $status = $queryNameGenerator->generateParameterName('status');
        $now = $queryNameGenerator->generateParameterName('now');
        $queryBuilder
            ->andWhere(\sprintf('%s.status = :%s', $alias, $status))
            ->andWhere(\sprintf('%s.endsAt > :%s', $alias, $now))
            ->setParameter($status, EventStatus::Published)
            ->setParameter($now, $this->clock->now(), Types::DATETIME_IMMUTABLE);
    }

    public function applyToItem(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, array $identifiers, ?Operation $operation = null, array $context = []): void
    {
        if (Event::class !== $resourceClass || $this->security->isGranted('ROLE_ADMIN')) {
            return;
        }

        $alias = $queryBuilder->getRootAliases()[0];
        $draft = $queryNameGenerator->generateParameterName('draft');
        $user = $this->security->getUser();

        if (!$user instanceof User) {
            $queryBuilder->andWhere(\sprintf('%s.status != :%s', $alias, $draft))
                ->setParameter($draft, EventStatus::Draft);

            return;
        }

        $organizer = $queryNameGenerator->generateParameterName('organizer');
        $queryBuilder->andWhere(\sprintf('(%s.status != :%s OR %s.organizer = :%s)', $alias, $draft, $alias, $organizer))
            ->setParameter($draft, EventStatus::Draft)
            ->setParameter($organizer, $user);
    }
}
