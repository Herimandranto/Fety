<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Event;
use App\Enum\EventStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Event>
 */
class EventRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Event::class);
    }

    public function slugExists(string $slug): bool
    {
        return null !== $this->findOneBy(['slug' => $slug]);
    }

    /**
     * Published events whose end date is past: candidates for the "complete" transition.
     *
     * @return list<Event>
     */
    public function findFinishedPublished(\DateTimeImmutable $now, int $limit = 100): array
    {
        /** @var list<Event> */
        return $this->createQueryBuilder('e')
            ->where('e.status = :status')
            ->andWhere('e.endsAt < :now')
            ->setParameter('status', EventStatus::Published)
            ->setParameter('now', $now)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
