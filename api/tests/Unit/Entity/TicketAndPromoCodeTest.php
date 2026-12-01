<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\Event;
use App\Entity\Order;
use App\Entity\PromoCode;
use App\Entity\TicketType;
use App\Entity\User;
use App\Enum\TicketStatus;
use PHPUnit\Framework\TestCase;

final class TicketAndPromoCodeTest extends TestCase
{
    public function testTicketCanBeScannedOnlyOnce(): void
    {
        $customer = (new User())->setEmail('a@b.fr')->setFirstName('Lova')->setLastName('Rasoa');
        $order = new Order($customer, new Event(), 'FT-TEST0001', new \DateTimeImmutable('+15 minutes'));
        $item = $order->addItem((new TicketType())->setName('Standard')->setPriceCents(1000), 1);
        $item->issueTickets(1);
        $ticket = $order->getTickets()[0];
        $staff = (new User())->setEmail('staff@b.fr');

        self::assertSame('Lova Rasoa', $ticket->getHolderName());
        self::assertMatchesRegularExpression('/^[0-9A-F]{20}$/', $ticket->getCode());

        $ticket->markUsed($staff, new \DateTimeImmutable('2026-06-01 20:05'));
        self::assertSame(TicketStatus::Used, $ticket->getStatus());
        self::assertSame($staff, $ticket->getScannedBy());

        $this->expectException(\LogicException::class);
        $ticket->markUsed($staff, new \DateTimeImmutable('2026-06-01 20:06'));
    }

    public function testPromoCodeUsability(): void
    {
        $now = new \DateTimeImmutable('2026-06-01 12:00');
        $promo = (new PromoCode())->setCode(' summer-26 ')->setPercentOff(20);

        self::assertSame('SUMMER-26', $promo->getCode());
        self::assertTrue($promo->isUsable($now));

        self::assertFalse((clone $promo)->setActive(false)->isUsable($now));
        self::assertFalse((clone $promo)->setExpiresAt(new \DateTimeImmutable('2026-05-31'))->isUsable($now));
        self::assertTrue((clone $promo)->setMaxUses(1)->isUsable($now), 'usedCount 0 < maxUses 1');
    }
}
