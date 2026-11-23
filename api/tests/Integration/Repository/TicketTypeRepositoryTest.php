<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Factory\PromoCodeFactory;
use App\Factory\TicketTypeFactory;
use App\Repository\PromoCodeRepository;
use App\Repository\TicketTypeRepository;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

final class TicketTypeRepositoryTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    public function testReserveTakesSeatsOnlyWhenEnoughRemain(): void
    {
        $ticketType = TicketTypeFactory::createOne(['quota' => 5]);
        $repository = self::getContainer()->get(TicketTypeRepository::class);

        self::assertTrue($repository->reserve($ticketType, 3));
        self::assertSame(3, $ticketType->getSold());

        self::assertFalse($repository->reserve($ticketType, 3), 'only 2 seats left');
        self::assertSame(3, $ticketType->getSold(), 'a refused reservation changes nothing');

        self::assertTrue($repository->reserve($ticketType, 2));
        self::assertTrue($ticketType->isSoldOut());
    }

    public function testReleaseGivesSeatsBack(): void
    {
        $ticketType = TicketTypeFactory::createOne(['quota' => 5]);
        $repository = self::getContainer()->get(TicketTypeRepository::class);

        $repository->reserve($ticketType, 4);
        $repository->release($ticketType, 4);

        self::assertSame(0, $ticketType->getSold());
    }

    public function testDatabaseRejectsOversellingEvenWithoutTheRepository(): void
    {
        $ticketType = TicketTypeFactory::createOne(['quota' => 5]);
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();

        $this->expectException(DriverException::class); // CHECK constraint chk_ticket_types_stock

        $connection->executeStatement('UPDATE ticket_types SET sold = 6 WHERE id = ?', [$ticketType->getId()->toRfc4122()]);
    }

    public function testPromoCodeConsumptionRespectsMaxUses(): void
    {
        $promo = PromoCodeFactory::createOne(['maxUses' => 1]);
        $repository = self::getContainer()->get(PromoCodeRepository::class);

        self::assertTrue($repository->consume($promo));
        self::assertFalse($repository->consume($promo));
        self::assertSame(1, $promo->getUsedCount());

        $repository->release($promo);
        self::assertSame(0, $promo->getUsedCount());
    }
}
