<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\Event;
use App\Entity\Order;
use App\Entity\PromoCode;
use App\Entity\TicketType;
use App\Entity\User;
use PHPUnit\Framework\TestCase;

final class OrderTest extends TestCase
{
    public function testTotalsAreComputedFromItems(): void
    {
        $order = $this->newOrder();
        $order->addItem($this->ticketType(2500), 2);
        $order->addItem($this->ticketType(1000), 1);

        self::assertSame(6000, $order->getSubtotalCents());
        self::assertSame(0, $order->getDiscountCents());
        self::assertSame(6000, $order->getTotalCents());
        self::assertSame(3, $order->getTicketCount());
    }

    public function testPromoCodeDiscountIsRoundedDown(): void
    {
        $order = $this->newOrder();
        $order->addItem($this->ticketType(999), 1);
        $order->applyPromoCode((new PromoCode())->setCode('TEST')->setPercentOff(15));

        // 15 % of 999 = 149.85 → 149: the customer never gets more than promised.
        self::assertSame(149, $order->getDiscountCents());
        self::assertSame(850, $order->getTotalCents());
    }

    public function testItemFreezesNameAndPriceAtPurchaseTime(): void
    {
        $ticketType = $this->ticketType(2000)->setName('Early bird');
        $item = $this->newOrder()->addItem($ticketType, 1);

        $ticketType->setName('Standard')->setPriceCents(3000);

        self::assertSame('Early bird', $item->getLabel());
        self::assertSame(2000, $item->getUnitPriceCents());
    }

    public function testIssueTicketsCreatesOneTicketPerSeatAndIsIdempotent(): void
    {
        $order = $this->newOrder();
        $item = $order->addItem($this->ticketType(1000), 3);

        self::assertSame(3, $item->getMissingTicketCount());
        self::assertSame(15, $item->issueTickets(12));
        self::assertSame(0, $item->getMissingTicketCount());
        self::assertSame(15, $item->issueTickets(15)); // e.g. a payment webhook delivered twice

        self::assertCount(3, $order->getTickets());
        self::assertCount(3, array_unique(array_map(static fn ($t) => $t->getCode(), $order->getTickets())));
        self::assertSame([12, 13, 14], array_map(static fn ($t) => $t->getNumber(), $order->getTickets()));
    }

    public function testQuantityMustBePositive(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->newOrder()->addItem($this->ticketType(1000), 0);
    }

    private function newOrder(): Order
    {
        $customer = (new User())->setEmail('lova@example.com')->setFirstName('Lova')->setLastName('Rasoa');

        return new Order($customer, new Event(), 'FT-TEST0001', new \DateTimeImmutable('+15 minutes'));
    }

    private function ticketType(int $priceCents): TicketType
    {
        return (new TicketType())->setName('Standard')->setPriceCents($priceCents)->setQuota(100);
    }
}
