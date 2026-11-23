<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Event;
use App\Entity\PromoCode;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;

/**
 * @extends ServiceEntityRepository<PromoCode>
 */
class PromoCodeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PromoCode::class);
    }

    public function findOneForEvent(Event $event, string $code): ?PromoCode
    {
        return $this->findOneBy(['event' => $event, 'code' => strtoupper(trim($code))]);
    }

    /**
     * Atomically counts one use, unless the limit is reached (same idea as
     * TicketTypeRepository::reserve()).
     */
    public function consume(PromoCode $promoCode): bool
    {
        $affected = $this->getEntityManager()->createQuery(
            'UPDATE '.PromoCode::class.' p
             SET p.usedCount = p.usedCount + 1
             WHERE p.id = :id AND (p.maxUses IS NULL OR p.usedCount < p.maxUses)'
        )
            ->setParameter('id', $promoCode->getId(), UuidType::NAME)
            ->execute();

        $this->getEntityManager()->refresh($promoCode);

        return 1 === $affected;
    }

    public function release(PromoCode $promoCode): void
    {
        $this->getEntityManager()->createQuery(
            'UPDATE '.PromoCode::class.' p
             SET p.usedCount = p.usedCount - 1
             WHERE p.id = :id AND p.usedCount > 0'
        )
            ->setParameter('id', $promoCode->getId(), UuidType::NAME)
            ->execute();

        $this->getEntityManager()->refresh($promoCode);
    }
}
