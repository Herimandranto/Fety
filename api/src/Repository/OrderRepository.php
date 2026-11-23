<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Order;
use App\Enum\OrderStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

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

    /**
     * Pending orders whose hold time is over.
     *
     * @return list<Order>
     */
    public function findExpiredPending(\DateTimeImmutable $now, int $limit = 200): array
    {
        /** @var list<Order> */
        return $this->createQueryBuilder('o')
            ->where('o.status = :status')
            ->andWhere('o.expiresAt <= :now')
            ->setParameter('status', OrderStatus::Pending)
            ->setParameter('now', $now)
            ->orderBy('o.expiresAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
