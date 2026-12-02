<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\PlatformSettings;
use App\Money\Currency;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PlatformSettings>
 */
class PlatformSettingsRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PlatformSettings::class);
    }

    /** The settings row, created with the defaults if missing (fresh database, tests). */
    public function current(): PlatformSettings
    {
        $settings = $this->find(PlatformSettings::ID);
        if (null === $settings) {
            $settings = new PlatformSettings();
            $this->getEntityManager()->persist($settings);
            $this->getEntityManager()->flush();
        }

        return $settings;
    }

    public function currency(): string
    {
        return $this->find(PlatformSettings::ID)?->getCurrency() ?? Currency::DEFAULT;
    }

    /**
     * Moves the events without any order to $currency.
     *
     * @return array{switched: int, kept: int}
     */
    public function switchEventsCurrency(string $currency): array
    {
        $db = $this->getEntityManager()->getConnection();
        $switched = (int) $db->executeStatement(
            'UPDATE events SET currency = :currency WHERE currency <> :currency AND NOT EXISTS (SELECT 1 FROM orders o WHERE o.event_id = events.id)',
            ['currency' => $currency],
        );
        $kept = (int) $db->fetchOne('SELECT COUNT(*) FROM events WHERE currency <> :currency', ['currency' => $currency]);

        return ['switched' => $switched, 'kept' => $kept];
    }
}
