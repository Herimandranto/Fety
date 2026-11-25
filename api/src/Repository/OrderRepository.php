<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Event;
use App\Entity\Order;
use App\Entity\User;
use App\Enum\OrderStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<Order>
 */
class OrderRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Order::class);
    }

    public function referenceExists(string $reference): bool
    {
        return null !== $this->findOneBy(['reference' => $reference]);
    }

    public function findOneByPaymentReference(string $paymentReference): ?Order
    {
        return $this->findOneBy(['paymentReference' => $paymentReference]);
    }

    /** A pending order still holding seats for this customer and event (anti-hoarding rule). */
    public function hasPendingOrder(User $customer, Event $event, \DateTimeImmutable $now): bool
    {
        return null !== $this->createQueryBuilder('o')
            ->select('o.id')
            ->where('o.customer = :customer AND o.event = :event')
            ->andWhere('o.status = :status AND o.expiresAt > :now')
            ->setParameter('customer', $customer)
            ->setParameter('event', $event)
            ->setParameter('status', OrderStatus::Pending)
            ->setParameter('now', $now)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @param list<OrderStatus> $statuses
     *
     * @return list<Uuid>
     */
    public function findIdsByEventAndStatus(Uuid $eventId, array $statuses): array
    {
        /** @var list<array{id: Uuid}> $rows */
        $rows = $this->createQueryBuilder('o')
            ->select('o.id')
            ->where('IDENTITY(o.event) = :event')
            ->andWhere('o.status IN (:statuses)')
            ->setParameter('event', $eventId, UuidType::NAME)
            ->setParameter('statuses', $statuses)
            ->getQuery()
            ->getResult();

        return array_column($rows, 'id');
    }

    /**
     * Ids of pending orders whose hold time is over, oldest first. Ids only:
     * each order is then locked and re-read in its own transaction.
     *
     * @return list<Uuid>
     */
    public function findExpiredPendingIds(\DateTimeImmutable $now, int $limit = 200): array
    {
        /** @var list<array{id: Uuid}> $rows */
        $rows = $this->createQueryBuilder('o')
            ->select('o.id')
            ->where('o.status = :status')
            ->andWhere('o.expiresAt <= :now')
            ->setParameter('status', OrderStatus::Pending)
            ->setParameter('now', $now)
            ->orderBy('o.expiresAt', \SortDirection::Ascending) // native in PHP 8.6, polyfilled until then
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return array_column($rows, 'id');
    }
}
