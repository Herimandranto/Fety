<?php

declare(strict_types=1);

namespace App\Tests\Api\Stats;

use App\Entity\Event;
use App\Entity\TicketType;
use App\Entity\User;
use App\Factory\EventFactory;
use App\Factory\TicketTypeFactory;
use App\Factory\UserFactory;
use App\Tests\Api\Checkout\CheckoutTestCase;
use Doctrine\DBAL\Connection;

final class StatsTest extends CheckoutTestCase
{
    public function testEventDashboardFigures(): void
    {
        $event = EventFactory::new()->published()->startingIn(10)->create(['timezone' => 'Europe/Paris']);
        $standard = TicketTypeFactory::createOne(['event' => $event, 'name' => 'Standard', 'priceCents' => 2500, 'quota' => 10, 'position' => 0]);
        $invitation = TicketTypeFactory::createOne(['event' => $event, 'name' => 'Invitation', 'priceCents' => 0, 'quota' => 5, 'position' => 1]);
        $organizer = self::organizerOf($standard);

        $refundedOrder = $this->paidOrder(UserFactory::createOne(), [[$standard, 2]]);
        static::clientAs($organizer)->request('POST', '/api/orders/'.$refundedOrder.'/refund');
        self::assertResponseIsSuccessful();
        self::runWorker();
        $this->paidOrder(UserFactory::createOne(), [[$standard, 3]]);
        $this->order(UserFactory::createOne(), [[$standard, 1]]); // left pending
        $this->order(UserFactory::createOne(), [[$invitation, 2]]); // free: paid at once

        // One ticket scanned at the door.
        $code = (string) self::dbValue("SELECT code FROM tickets WHERE status = 'valid' ORDER BY issued_at LIMIT 1");
        static::clientAs($organizer)->request('POST', '/api/events/'.$event->getId().'/scan', ['json' => ['code' => $code]]);
        self::assertResponseIsSuccessful();

        $stats = static::clientAs($organizer)->request('GET', $this->statsUrl($event))->toArray();
        self::assertResponseIsSuccessful();

        self::assertSame((string) $event->getId(), $stats['id']);
        self::assertSame('published', $stats['status']);

        $sales = $stats['sales'];
        self::assertSame([
            'capacity' => 15,
            'sold' => 5,
            'held' => 1,
            'available' => 9,
            'fillRate' => 0.3333,
            'orders' => ['pending' => 1, 'paid' => 2, 'cancelled' => 0, 'expired' => 0, 'refunded' => 1],
            'grossCents' => 12500,
            'refundedCents' => 5000,
            'netCents' => 7500,
            'discountCents' => 0,
            'averageOrderCents' => 3750,
        ], $sales['summary']);

        self::assertSame(
            [['Standard', 3, 1, 6, 0.3, 7500], ['Invitation', 2, 0, 3, 0.4, 0]],
            array_map(static fn (array $t): array => [$t['name'], $t['sold'], $t['held'], $t['available'], $t['fillRate'], $t['revenueCents']], $sales['ticketTypes']),
        );

        $today = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Paris'))->format('Y-m-d');
        self::assertSame([['date' => $today, 'orders' => 2, 'tickets' => 5, 'revenueCents' => 7500]], $sales['salesByDay']);

        $attendance = $stats['attendance'];
        self::assertSame(5, $attendance['ticketsIssued'], 'refunded tickets are cancelled, not counted');
        self::assertSame(1, $attendance['checkedIn']);
        self::assertSame(4, $attendance['notYetArrived']);
        self::assertSame(0.2, $attendance['checkInRate']);
        self::assertNotNull($attendance['lastCheckInAt']);
        self::assertCount(1, $attendance['checkInsBySlot']);
        self::assertSame(1, $attendance['checkInsBySlot'][0]['entries']);
    }

    public function testSalesByDayFillsTheGapsInTheEventTimeZone(): void
    {
        $ticketType = self::onSale(['priceCents' => 0]);
        $event = self::eventOf($ticketType);
        $first = $this->order(UserFactory::createOne(), [[$ticketType, 1]]);
        $second = $this->order(UserFactory::createOne(), [[$ticketType, 2]]);

        // 23:30 UTC on Nov 1 is already Nov 2 (00:30) in Paris; the second sale is 2 days later.
        $db = static::getContainer()->get(Connection::class);
        $db->executeStatement("UPDATE orders SET paid_at = '2026-11-01 23:30:00' WHERE id = ?", [$first]);
        $db->executeStatement("UPDATE orders SET paid_at = '2026-11-04 10:00:00' WHERE id = ?", [$second]);

        $stats = static::clientAs(self::organizerOf($ticketType))->request('GET', $this->statsUrl($event))->toArray();

        self::assertSame([
            ['date' => '2026-11-02', 'orders' => 1, 'tickets' => 1, 'revenueCents' => 0],
            ['date' => '2026-11-03', 'orders' => 0, 'tickets' => 0, 'revenueCents' => 0],
            ['date' => '2026-11-04', 'orders' => 1, 'tickets' => 2, 'revenueCents' => 0],
        ], $stats['sales']['salesByDay']);
    }

    public function testSalesFiguresAreCachedUntilAnOrderChanges(): void
    {
        $ticketType = self::onSale(['priceCents' => 2500, 'quota' => 10]);
        $event = self::eventOf($ticketType);
        $organizer = self::organizerOf($ticketType);

        $before = static::clientAs($organizer)->request('GET', $this->statsUrl($event))->toArray();
        self::assertSame(10, $before['sales']['summary']['capacity']);

        // Behind Doctrine's back: no invalidation, the cached figures are served.
        static::getContainer()->get(Connection::class)
            ->executeStatement('UPDATE ticket_types SET quota = 50 WHERE id = ?', [$ticketType->getId()->toRfc4122()]);
        $cached = static::clientAs($organizer)->request('GET', $this->statsUrl($event))->toArray();
        self::assertSame(10, $cached['sales']['summary']['capacity']);
        self::assertSame($before['sales']['computedAt'], $cached['sales']['computedAt']);

        // A new order (web request) invalidates the event's figures...
        $orderId = $this->order(UserFactory::createOne(), [[$ticketType, 2]]);
        $afterOrder = static::clientAs($organizer)->request('GET', $this->statsUrl($event))->toArray()['sales']['summary'];
        self::assertSame(50, $afterOrder['capacity']);
        self::assertSame(2, $afterOrder['held']);
        self::assertSame(0, $afterOrder['sold']);

        // ... and so does its payment, confirmed by the worker.
        $this->pay($orderId);
        $afterPayment = static::clientAs($organizer)->request('GET', $this->statsUrl($event))->toArray()['sales']['summary'];
        self::assertSame(0, $afterPayment['held']);
        self::assertSame(2, $afterPayment['sold']);
        self::assertSame(5000, $afterPayment['netCents']);
    }

    public function testOnlyTheOrganizerOrAnAdminSeesTheFigures(): void
    {
        $ticketType = self::onSale();
        $url = $this->statsUrl(self::eventOf($ticketType));

        static::client()->request('GET', $url);
        self::assertResponseStatusCodeSame(401);

        static::clientAs(UserFactory::createOne())->request('GET', $url);
        self::assertResponseStatusCodeSame(403, 'a customer');

        static::clientAs(UserFactory::new()->organizer()->create())->request('GET', $url);
        self::assertResponseStatusCodeSame(403, 'another organizer');

        static::clientAs(UserFactory::new()->admin()->create())->request('GET', $url);
        self::assertResponseIsSuccessful();

        static::clientAs(self::organizerOf($ticketType))->request('GET', '/api/organizer/events/01936f7e-0000-7000-8000-000000000000/stats');
        self::assertResponseStatusCodeSame(404);
        static::clientAs(self::organizerOf($ticketType))->request('GET', '/api/organizer/events/not-a-uuid/stats');
        self::assertResponseStatusCodeSame(404);
    }

    public function testOrganizerOverview(): void
    {
        $organizer = UserFactory::new()->organizer()->create();
        $soon = TicketTypeFactory::createOne([
            'event' => EventFactory::new()->published()->startingIn(3)->with(['organizer' => $organizer, 'title' => 'Bientôt']),
            'priceCents' => 2000,
            'quota' => 100,
        ]);
        TicketTypeFactory::createOne([
            'event' => EventFactory::new()->published()->startingIn(20)->with(['organizer' => $organizer, 'title' => 'Plus tard']),
            'quota' => 50,
        ]);
        EventFactory::createOne(['organizer' => $organizer]); // draft
        $elsewhere = self::onSale(['priceCents' => 0]); // another organizer's sales never count
        $this->order(UserFactory::createOne(), [[$elsewhere, 3]]);

        $this->pay($this->order(UserFactory::createOne(), [[$soon, 4]]));

        $overview = static::clientAs($organizer)->request('GET', '/api/organizer/stats')->toArray();
        self::assertResponseIsSuccessful();
        self::assertSame(['draft' => 1, 'published' => 2, 'cancelled' => 0, 'completed' => 0], $overview['eventsByStatus']);
        self::assertSame(4, $overview['ticketsSold']);
        self::assertSame([['currency' => 'EUR', 'paidOrders' => 1, 'netCents' => 8000, 'refundedCents' => 0]], $overview['revenue']);
        self::assertSame(
            [['Bientôt', 100, 4, 0.04], ['Plus tard', 50, 0, 0.0]],
            array_map(static fn (array $e): array => [$e['title'], $e['capacity'], $e['sold'], $e['fillRate']], $overview['upcomingEvents']),
        );

        // Cached, then refreshed by the next order on one of the organizer's events.
        $this->pay($this->order(UserFactory::createOne(), [[$soon, 1]]));
        $refreshed = static::clientAs($organizer)->request('GET', '/api/organizer/stats')->toArray();
        self::assertSame(5, $refreshed['ticketsSold']);

        static::clientAs(UserFactory::createOne())->request('GET', '/api/organizer/stats');
        self::assertResponseStatusCodeSame(403);
    }

    private function statsUrl(Event $event): string
    {
        return '/api/organizer/events/'.$event->getId().'/stats';
    }

    /**
     * @param array<int, array{TicketType, int}> $lines
     *
     * @return string the order id
     */
    private function order(User $customer, array $lines): string
    {
        $order = static::clientAs($customer)->request('POST', '/api/orders', ['json' => self::cart($lines)])->toArray();
        self::assertResponseStatusCodeSame(201);
        self::runWorker(); // free orders queue their confirmation e-mail

        return $order['id'];
    }

    /**
     * @param array<int, array{TicketType, int}> $lines
     */
    private function paidOrder(User $customer, array $lines): string
    {
        $id = $this->order($customer, $lines);
        $this->pay($id);

        return $id;
    }

    /** Demo payment of a pending order, confirmed by the worker as in production. */
    private function pay(string $orderId): void
    {
        $customer = static::getContainer()->get(Connection::class)
            ->fetchOne('SELECT u.email FROM orders o JOIN users u ON u.id = o.customer_id WHERE o.id = ?', [$orderId]);
        $client = static::clientAs(UserFactory::find(['email' => $customer]));
        $client->request('POST', '/api/orders/'.$orderId.'/checkout');
        $client->request('POST', '/api/orders/'.$orderId.'/fake-payment');
        self::assertResponseStatusCodeSame(202);
        self::runWorker();
    }
}
