<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\TicketType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;

/**
 * @extends ServiceEntityRepository<TicketType>
 */
class TicketTypeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TicketType::class);
    }

    /**
     * Atomically takes $quantity seats if — and only if — enough remain.
     *
     * The check and the increment happen in ONE SQL statement, so two concurrent
     * buyers can never both get the last seat (the database serializes the row
     * update). A read-then-write in PHP would oversell under load.
     *
     * Note: this bypasses the Unit of Work; the in-memory entity is refreshed.
     *
     * @return bool false when not enough seats are left
     */
    public function reserve(TicketType $ticketType, int $quantity): bool
    {
        $affected = $this->getEntityManager()->createQuery(
            'UPDATE '.TicketType::class.' t
             SET t.sold = t.sold + :quantity
             WHERE t.id = :id AND t.sold + :quantity <= t.quota'
        )
            ->setParameter('quantity', $quantity)
            ->setParameter('id', $ticketType->getId(), UuidType::NAME)
            ->execute();

        $this->getEntityManager()->refresh($ticketType);

        return 1 === $affected;
    }

    /** Gives seats back (order expired, cancelled or refunded). */
    public function release(TicketType $ticketType, int $quantity): void
    {
        $this->getEntityManager()->createQuery(
            'UPDATE '.TicketType::class.' t
             SET t.sold = t.sold - :quantity
             WHERE t.id = :id AND t.sold >= :quantity'
        )
            ->setParameter('quantity', $quantity)
            ->setParameter('id', $ticketType->getId(), UuidType::NAME)
            ->execute();

        $this->getEntityManager()->refresh($ticketType);
    }
}
