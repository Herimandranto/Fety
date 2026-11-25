<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Event;
use App\Entity\Ticket;
use App\Entity\User;
use App\Enum\TicketStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;

/**
 * @extends ServiceEntityRepository<Ticket>
 */
class TicketRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Ticket::class);
    }

    public function findOneByCode(string $code): ?Ticket
    {
        return $this->findOneBy(['code' => self::normalize($code)]);
    }

    /**
     * Marks the ticket used if — and only if — it is valid and for this event.
     *
     * One conditional UPDATE: two gates scanning the same screenshot at the
     * same second cannot both admit it, the database lets exactly one through.
     *
     * @return bool true when this call admitted the ticket
     */
    public function admit(string $code, Event $event, User $staff, \DateTimeImmutable $at): bool
    {
        $affected = $this->getEntityManager()->createQuery(
            'UPDATE '.Ticket::class.' t
             SET t.status = :used, t.usedAt = :at, t.scannedBy = :staff
             WHERE t.code = :code AND t.event = :event AND t.status = :valid'
        )
            ->setParameter('used', TicketStatus::Used->value)
            ->setParameter('valid', TicketStatus::Valid->value)
            ->setParameter('at', $at, Types::DATETIME_IMMUTABLE)
            ->setParameter('staff', $staff->getId(), UuidType::NAME)
            ->setParameter('event', $event->getId(), UuidType::NAME)
            ->setParameter('code', self::normalize($code))
            ->execute();

        return 1 === $affected;
    }

    /** Hand-typed codes: case and spaces do not matter. */
    private static function normalize(string $code): string
    {
        return strtoupper(preg_replace('/\s+/', '', $code) ?? '');
    }
}
