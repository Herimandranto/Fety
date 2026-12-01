<?php

declare(strict_types=1);

namespace App\Tests\Api\Seating;

use App\Entity\Event;
use App\Entity\TicketType;
use App\Entity\User;
use App\Entity\Venue;
use App\Entity\VenueSection;
use App\Factory\EventFactory;
use App\Factory\TicketTypeFactory;
use App\Factory\UserFactory;
use App\Factory\VenueFactory;
use App\Factory\VenueSectionFactory;
use App\Tests\Api\Checkout\CheckoutTestCase;

/**
 * Note: API Platform's test client is shared. Every helper below that reads
 * the seat map opens its own client, so ids are computed BEFORE opening the
 * authenticated client that sends the request under test.
 */
final class SeatingTest extends CheckoutTestCase
{
    public function testAdminsLayOutVenuePlans(): void
    {
        $venue = VenueFactory::createOne(['capacity' => 30]);

        static::clientAs(UserFactory::new()->organizer()->create())->request('POST', '/api/venue_sections', ['json' => self::section($venue, 2, 5)]);
        self::assertResponseStatusCodeSame(403);

        $admin = UserFactory::new()->admin()->create();
        static::clientAs($admin)->request('POST', '/api/venue_sections', ['json' => ['name' => 'Parterre', 'firstRow' => 'Y'] + self::section($venue, 3, 8)]);
        self::assertResponseStatusCodeSame(201);

        static::clientAs($admin)->request('POST', '/api/venue_sections', ['json' => ['originY' => 5] + self::section($venue, 1, 7)]);
        self::assertResponseStatusCodeSame(422, '24 + 7 seats > capacity 30');
        self::assertJsonContains(['violations' => [['propertyPath' => 'rowCount']]]);

        $plan = static::client()->request('GET', '/api/venues/'.$venue->getId().'/plan')->toArray();
        self::assertCount(1, $plan['sections']);
        self::assertSame(['Y', 'Z', 'AA'], array_column($plan['sections'][0]['rows'], 'label'));
        self::assertSame(range(1, 8), array_column($plan['sections'][0]['rows'][2]['seats'], 'number'));

        $seat = $plan['sections'][0]['rows'][0]['seats'][3]['id'];
        $data = static::clientAs($admin)
            ->request('PATCH', '/api/seats/'.$seat, ['headers' => ['Content-Type' => 'application/merge-patch+json'], 'json' => ['active' => false]])
            ->toArray();
        self::assertSame('Parterre · Rang Y · Siège 4', $data['label']);
        self::assertFalse($data['active']);
    }

    public function testBlocksHaveAColorAndCannotOverlap(): void
    {
        $venue = VenueFactory::createOne(['capacity' => 500]);
        $admin = UserFactory::new()->admin()->create();
        $client = static::clientAs($admin);

        // 10 seats wide at x=0: footprint x -1…9, name line + 4 rows at y 0…4.
        $client->request('POST', '/api/venue_sections', ['json' => ['name' => 'Parterre', 'color' => '#7C3AED'] + self::section($venue, 4, 10)]);
        self::assertResponseStatusCodeSame(201);
        self::assertJsonContains(['color' => '#7c3aed']);

        $client->request('POST', '/api/venue_sections', ['json' => ['originX' => 10] + self::section($venue, 4, 6)]);
        self::assertResponseStatusCodeSame(422, 'no aisle: its row labels would sit on the Parterre');
        self::assertJsonContains(['violations' => [['propertyPath' => 'originX', 'code' => 'section_overlap']]]);

        $client->request('POST', '/api/venue_sections', ['json' => ['originX' => 11, 'color' => 'orange'] + self::section($venue, 4, 6)]);
        self::assertResponseStatusCodeSame(422);
        self::assertJsonContains(['violations' => [['propertyPath' => 'color']]]);

        $balcony = $client->request('POST', '/api/venue_sections', ['json' => ['originX' => 11] + self::section($venue, 4, 6)])->toArray();
        self::assertResponseStatusCodeSame(201);
        self::assertSame(VenueSection::DEFAULT_COLOR, $balcony['color']);

        $patch = static fn (array $json) => $client->request('PATCH', '/api/venue_sections/'.$balcony['id'], ['headers' => ['Content-Type' => 'application/merge-patch+json'], 'json' => $json]);
        $patch(['originX' => 5]);
        self::assertResponseStatusCodeSame(422, 'moved onto the Parterre');
        $patch(['originX' => 0, 'originY' => 6, 'color' => '#d97706']);
        self::assertResponseIsSuccessful('moved below the Parterre');

        $plan = static::client()->request('GET', '/api/venues/'.$venue->getId().'/plan')->toArray();
        self::assertSame([['#d97706', 0, 6], ['#7c3aed', 0, 0]], array_map(static fn (array $s): array => [$s['color'], $s['originX'], $s['originY']], $plan['sections']));
    }

    public function testTheOrganizerPaintsThePlanAndSeatedQuotasFollow(): void
    {
        [$event, $vip, $gold] = $this->seatedEvent(published: false);
        $organizer = self::organizerOf($vip);

        static::clientAs($organizer)->request('POST', '/api/events/'.$event->getId().'/publish');
        self::assertResponseStatusCodeSame(422);
        self::assertJsonContains(['violations' => [['code' => 'seated_without_seats']]]);

        $map = $this->paint($organizer, $event, ['A' => $vip, 'B' => $gold]);
        self::assertSame(4, self::quota($vip));
        self::assertSame(4, self::quota($gold));
        self::assertSame($vip->getId()->toRfc4122(), $map['sections'][0]['rows'][0]['seats'][0]['ticketTypeId']);
        self::assertNull($map['sections'][0]['rows'][2]['seats'][0]['ticketTypeId'], 'row C not on sale');

        static::clientAs($organizer)->request('PATCH', '/api/ticket_types/'.$vip->getId(), ['headers' => ['Content-Type' => 'application/merge-patch+json'], 'json' => ['quota' => 50]]);
        self::assertResponseStatusCodeSame(422, 'the plan gives the quota');

        static::clientAs($organizer)->request('POST', '/api/events/'.$event->getId().'/publish');
        self::assertResponseIsSuccessful();

        static::clientAs(UserFactory::new()->organizer()->create())->request('POST', '/api/events/'.$event->getId().'/seating', ['json' => ['assignments' => [['seat' => $map['sections'][0]['rows'][2]['seats'][0]['id']]]]]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testCustomersBuySeatsAndGeneralAdmissionInOneOrder(): void
    {
        [$event, $vip] = $this->seatedEvent();
        $this->paint(self::organizerOf($vip), $event, ['A' => $vip]);
        $fanZone = TicketTypeFactory::createOne(['event' => $event, 'name' => 'Fan zone', 'priceCents' => 0, 'quota' => 2000]);
        $customer = UserFactory::createOne();
        [$a2, $a3, $a4] = $this->eventSeatIds($event, 'A', [2, 3, 4]);

        $order = static::clientAs($customer)->request('POST', '/api/orders', ['json' => [
            'items' => [['ticketType' => '/api/ticket_types/'.$fanZone->getId(), 'quantity' => 3]],
            'seats' => [$a2, $a3],
        ]])->toArray();
        self::assertResponseStatusCodeSame(201);
        self::assertSame(5, array_sum(array_column($order['items'], 'quantity')));
        self::assertContains(['Parterre · Rang A · Siège 2', 'Parterre · Rang A · Siège 3'], array_column($order['items'], 'seatLabels'));
        self::assertTrue($this->seatState($event, 'A', 2)['taken']);
        self::assertSame(2, self::sold($vip));

        // Someone else wants A3 (taken) and A4 (free): all or nothing.
        static::clientAs(UserFactory::createOne())->request('POST', '/api/orders', ['json' => [
            'items' => [['ticketType' => '/api/ticket_types/'.$fanZone->getId(), 'quantity' => 1]],
            'seats' => [$a3, $a4],
        ]]);
        self::assertResponseStatusCodeSame(422);
        self::assertJsonContains(['violations' => [['propertyPath' => 'seats', 'message' => 'Déjà réservé entre-temps : Parterre · Rang A · Siège 3. Choisissez d\'autres places.']]]);
        self::assertFalse($this->seatState($event, 'A', 4)['taken']);
        self::assertSame(2, self::sold($vip));
        self::assertSame(3, self::sold($fanZone), 'rolled back');

        // Payment → tickets numbered, the seated ones carry their seat.
        static::clientAs($customer)->request('POST', '/api/orders/'.$order['id'].'/checkout');
        self::assertResponseIsSuccessful();
        static::clientAs($customer)->request('POST', '/api/orders/'.$order['id'].'/fake-payment');
        self::assertResponseStatusCodeSame(202);
        self::runWorker();

        $tickets = static::clientAs($customer)->request('GET', '/api/me/tickets')->toArray();
        self::assertCount(5, $tickets);
        self::assertEqualsCanonicalizing([1, 2, 3, 4, 5], array_column($tickets, 'number'));
        // Null fields are omitted from API Platform output: fan zone tickets have no seatLabel.
        self::assertEqualsCanonicalizing(['Parterre · Rang A · Siège 2', 'Parterre · Rang A · Siège 3', null, null, null], array_map(static fn (array $t): ?string => $t['seatLabel'] ?? null, $tickets));
    }

    public function testCancellingAnOrderPutsItsSeatsBackOnSale(): void
    {
        [$event, $vip] = $this->seatedEvent();
        $this->paint(self::organizerOf($vip), $event, ['A' => $vip]);
        $customer = UserFactory::createOne();
        $seats = $this->eventSeatIds($event, 'A', [1]);

        $order = static::clientAs($customer)->request('POST', '/api/orders', ['json' => ['seats' => $seats]])->toArray();
        self::assertResponseStatusCodeSame(201);
        self::assertTrue($this->seatState($event, 'A', 1)['taken']);

        static::clientAs($customer)->request('POST', '/api/orders/'.$order['id'].'/cancel');
        self::assertResponseIsSuccessful();
        self::assertFalse($this->seatState($event, 'A', 1)['taken']);
        self::assertSame(0, self::sold($vip));
    }

    public function testSeatRules(): void
    {
        [$event, $vip, $gold] = $this->seatedEvent();
        $organizer = self::organizerOf($vip);
        $this->paint($organizer, $event, ['A' => $vip]);
        $customer = UserFactory::createOne();
        $threeSeats = $this->eventSeatIds($event, 'A', [1, 2, 3]);
        $a1 = $this->seatState($event, 'A', 1)['id'];

        static::clientAs($customer)->request('POST', '/api/orders', ['json' => ['items' => [['ticketType' => '/api/ticket_types/'.$vip->getId(), 'quantity' => 1]]]]);
        self::assertResponseStatusCodeSame(422, 'seated: pick seats on the plan');

        static::clientAs($customer)->request('POST', '/api/orders', ['json' => ['seats' => $threeSeats]]);
        self::assertResponseStatusCodeSame(422, 'maxPerOrder 2');
        self::assertJsonContains(['violations' => [['propertyPath' => 'seats']]]);

        static::clientAs($customer)->request('POST', '/api/orders', ['json' => ['seats' => [$threeSeats[0]]]]);
        self::assertResponseStatusCodeSame(201);

        // A held seat keeps its price.
        static::clientAs($organizer)->request('POST', '/api/events/'.$event->getId().'/seating', ['json' => ['assignments' => [
            ['seat' => $a1, 'ticketType' => $gold->getId()->toRfc4122()],
        ]]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(4, self::quota($vip));

        // Once used by an event, the venue layout is frozen.
        $admin = UserFactory::new()->admin()->create();
        static::clientAs($admin)->request('PATCH', '/api/seats/'.$a1, ['headers' => ['Content-Type' => 'application/merge-patch+json'], 'json' => ['active' => false]]);
        self::assertResponseStatusCodeSame(403);
        $section = $event->getVenue()?->getSections()->first();
        self::assertNotFalse($section);
        static::clientAs($admin)->request('DELETE', '/api/venue_sections/'.$section?->getId());
        self::assertResponseStatusCodeSame(403);

        // …and the event cannot move to another venue.
        $otherVenue = VenueFactory::createOne(['capacity' => 5000]);
        static::clientAs($organizer)->request('PATCH', '/api/events/'.$event->getId(), [
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
            'json' => ['venue' => '/api/venues/'.$otherVenue->getId()],
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertJsonContains(['violations' => [['propertyPath' => 'venue']]]);
    }

    /**
     * Event on a venue with one 3 × 4 block, and two seated ticket types (no seat yet).
     *
     * @return array{Event, TicketType, TicketType}
     */
    private function seatedEvent(bool $published = true): array
    {
        $venue = VenueFactory::createOne(['capacity' => 5000]);
        VenueSectionFactory::createOne(['venue' => $venue, 'name' => 'Parterre', 'rowCount' => 3, 'seatsPerRow' => 4]);
        $factory = EventFactory::new()->startingIn(10);
        $event = ($published ? $factory->published() : $factory)->create(['venue' => $venue]);
        $vip = TicketTypeFactory::new()->seated()->create(['event' => $event, 'name' => 'VIP', 'priceCents' => 9000, 'maxPerOrder' => 2]);
        $gold = TicketTypeFactory::new()->seated()->create(['event' => $event, 'name' => 'Or', 'priceCents' => 5000]);

        $em = self::getContainer()->get('doctrine')->getManager();
        $em->refresh($venue);
        $em->refresh($event);

        return [$event, $vip, $gold];
    }

    /**
     * The organizer paints whole rows with ticket types.
     *
     * @param array<string, TicketType> $rows
     *
     * @return array<string, mixed> the event seat map returned
     */
    private function paint(User $organizer, Event $event, array $rows): array
    {
        $client = static::clientAs($organizer);
        $map = $client->request('GET', '/api/events/'.$event->getId().'/seat_map')->toArray();

        $assignments = [];
        foreach ($map['sections'][0]['rows'] as $row) {
            foreach (isset($rows[$row['label']]) ? $row['seats'] : [] as $seat) {
                $assignments[] = ['seat' => $seat['id'], 'ticketType' => $rows[$row['label']]->getId()->toRfc4122()];
            }
        }

        $response = $client->request('POST', '/api/events/'.$event->getId().'/seating', ['json' => ['assignments' => $assignments]]);
        self::assertResponseIsSuccessful();

        return $response->toArray();
    }

    /**
     * @param list<int> $numbers
     *
     * @return list<string> event seat ids, what a buyer sends
     */
    private function eventSeatIds(Event $event, string $row, array $numbers): array
    {
        return array_map(fn (int $n): string => (string) $this->seatState($event, $row, $n)['eventSeatId'], $numbers);
    }

    /**
     * @return array<string, mixed> the seat as the public seat map shows it
     */
    private function seatState(Event $event, string $row, int $number): array
    {
        $map = static::client()->request('GET', '/api/events/'.$event->getId().'/seat_map')->toArray();
        foreach ($map['sections'][0]['rows'] as $r) {
            if ($r['label'] === $row) {
                return $r['seats'][$number - 1];
            }
        }

        throw new \LogicException("No row $row");
    }

    /**
     * @return array<string, mixed>
     */
    private static function section(Venue $venue, int $rows, int $seatsPerRow): array
    {
        return ['venue' => '/api/venues/'.$venue->getId(), 'name' => 'Balcon', 'rowCount' => $rows, 'seatsPerRow' => $seatsPerRow];
    }

    private static function quota(TicketType $ticketType): int
    {
        return (int) self::dbValue('SELECT quota FROM ticket_types WHERE id = ?', [$ticketType->getId()->toRfc4122()]);
    }
}
