<?php

declare(strict_types=1);

namespace App\Tests\Integration\Checkout;

use App\Checkout\OrderPlacer;
use App\Dto\Order\CreateOrderRequest;
use App\Dto\Order\OrderLine;
use App\Entity\Order;
use App\Entity\TicketType;
use App\Entity\User;
use App\Enum\OrderStatus;
use App\Factory\EventFactory;
use App\Factory\TicketTypeFactory;
use App\Factory\UserFactory;
use App\Message\ExpirePendingOrders;
use App\MessageHandler\ExpirePendingOrdersHandler;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Workflow\WorkflowInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

final class OrderExpiryTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use Factories;
    use ResetDatabase;

    public function testUnpaidOrdersExpireAfterTheHoldTimeAndReleaseTheirSeats(): void
    {
        $clock = self::mockTime('2026-12-01 10:00:00');
        $ticketType = $this->ticketTypeOnSale(quota: 5);
        $late = $this->place(UserFactory::createOne(), $ticketType, 2);
        $clock->sleep(10 * 60);
        $recent = $this->place(UserFactory::createOne(), $ticketType, 1);
        self::assertSame(3, $ticketType->getSold());

        $clock->sleep(6 * 60); // 16 min after the first order, 6 after the second

        self::assertSame(1, $this->expireJob());
        $this->em()->clear();

        self::assertSame(OrderStatus::Expired, $this->reload($late)->getStatus());
        self::assertSame(OrderStatus::Pending, $this->reload($recent)->getStatus());
        self::assertSame(1, $this->em()->find(TicketType::class, $ticketType->getId())?->getSold());

        self::assertSame(0, $this->expireJob(), 'running again changes nothing');
    }

    public function testAPaidOrderIsNeverExpired(): void
    {
        $clock = self::mockTime('2026-12-01 10:00:00');
        $ticketType = $this->ticketTypeOnSale(quota: 5);
        $order = $this->place(UserFactory::createOne(), $ticketType, 2);

        // Payment confirmed while the order is still listed as "to expire".
        $order->markPaid('fake', 'pay_123', $clock->now());
        self::getContainer()->get('state_machine.order')->apply($order, 'pay');
        $this->em()->flush();
        $clock->sleep(20 * 60);

        self::assertSame(0, $this->expireJob());
        self::assertSame(OrderStatus::Paid, $this->reload($order)->getStatus());
        self::assertSame(2, $this->em()->find(TicketType::class, $ticketType->getId())?->getSold());
    }

    public function testTheWorkflowRefusesToExpireAnOrderTwice(): void
    {
        self::mockTime('2026-12-01 10:00:00');
        $order = $this->place(UserFactory::createOne(), $this->ticketTypeOnSale(quota: 5), 1);

        /** @var WorkflowInterface $workflow */
        $workflow = self::getContainer()->get('state_machine.order');
        self::assertTrue($workflow->can($order, 'expire'));
        $workflow->apply($order, 'cancel');

        self::assertFalse($workflow->can($order, 'expire'));
        self::assertFalse($workflow->can($order, 'pay'), 'a cancelled order cannot be paid any more');
    }

    private function ticketTypeOnSale(int $quota): TicketType
    {
        return TicketTypeFactory::createOne([
            'event' => EventFactory::new()->published()->with([
                'startsAt' => new \DateTimeImmutable('2026-12-20 20:00'),
                'endsAt' => new \DateTimeImmutable('2026-12-20 23:00'),
            ]),
            'quota' => $quota,
        ]);
    }

    private function place(User $customer, TicketType $ticketType, int $quantity): Order
    {
        $line = new OrderLine();
        $line->ticketType = $ticketType;
        $line->quantity = $quantity;
        $request = new CreateOrderRequest();
        $request->items = [$line];

        return self::getContainer()->get(OrderPlacer::class)->place($customer, $request);
    }

    private function expireJob(): int
    {
        return self::getContainer()->get(ExpirePendingOrdersHandler::class)(new ExpirePendingOrders());
    }

    private function reload(Order $order): Order
    {
        $fresh = $this->em()->find(Order::class, $order->getId());
        \assert($fresh instanceof Order);
        $this->em()->refresh($fresh);

        return $fresh;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
