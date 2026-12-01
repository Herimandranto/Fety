<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Venue;
use App\Entity\VenueSection;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<VenueSection>
 */
class VenueSectionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, VenueSection::class);
    }

    /** Seats already laid out in the venue (all blocks, active or not). */
    public function countSeats(Venue $venue): int
    {
        return (int) $this->createQueryBuilder('s')
            ->select('COALESCE(SUM(s.rowCount * s.seatsPerRow), 0)')
            ->andWhere('s.venue = :venue')
            ->setParameter('venue', $venue)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
