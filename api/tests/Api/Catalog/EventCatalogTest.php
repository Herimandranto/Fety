<?php

declare(strict_types=1);

namespace App\Tests\Api\Catalog;

use App\Enum\EventCategory;
use App\Factory\EventFactory;
use App\Factory\TicketTypeFactory;
use App\Factory\UserFactory;
use App\Factory\VenueFactory;
use App\Tests\Api\ApiTestCase;

final class EventCatalogTest extends ApiTestCase
{
    public function testCatalogListsOnlyPublishedUpcomingEvents(): void
    {
        EventFactory::new()->published()->startingIn(10)->create(['title' => 'Visible']);
        EventFactory::new()->startingIn(10)->create(['title' => 'Brouillon']);
        EventFactory::new()->cancelled()->startingIn(10)->create(['title' => 'Annulé']);
        EventFactory::new()->published()->startingIn(-10)->create(['title' => 'Passé']);

        $response = static::client()->request('GET', '/api/events');

        self::assertResponseIsSuccessful();
        self::assertSame(['Visible'], array_column($response->toArray(), 'title'));
    }

    public function testCatalogCardsExposeAvailabilityButNotSalesFigures(): void
    {
        $event = EventFactory::new()->published()->startingIn(10)->create();
        TicketTypeFactory::createOne(['event' => $event, 'name' => 'VIP', 'priceCents' => 9000, 'quota' => 10]);
        TicketTypeFactory::createOne(['event' => $event, 'name' => 'Standard', 'priceCents' => 2500, 'quota' => 100]);

        $card = static::client()->request('GET', '/api/events')->toArray()[0];

        self::assertSame(2500, $card['minPriceCents']);
        self::assertFalse($card['soldOut']);
        self::assertSame(100, $card['ticketTypes'][1]['remaining'] ?? $card['ticketTypes'][0]['remaining']);
        self::assertArrayNotHasKey('quota', $card['ticketTypes'][0]);
        self::assertArrayNotHasKey('sold', $card['ticketTypes'][0]);
        self::assertArrayNotHasKey('description', $card, 'details only on the event page');
        self::assertArrayHasKey('displayName', $card['organizer']);
        self::assertArrayNotHasKey('email', $card['organizer']);
    }

    public function testSearchAndFilters(): void
    {
        $lyon = VenueFactory::createOne(['city' => 'Lyon', 'name' => 'Le Transbordeur']);
        $paris = VenueFactory::createOne(['city' => 'Paris', 'name' => 'Le Zénith']);
        EventFactory::new()->published()->startingIn(5)->create(['title' => 'Jazz à Lyon', 'venue' => $lyon, 'category' => EventCategory::Concert]);
        EventFactory::new()->published()->startingIn(6)->create(['title' => 'Théâtre de rue', 'venue' => $lyon, 'category' => EventCategory::Theatre]);
        EventFactory::new()->published()->startingIn(40)->create(['title' => 'Rock au Zénith', 'venue' => $paris, 'category' => EventCategory::Concert]);

        $titles = static fn (string $query): array => array_column(static::client()->request('GET', '/api/events?'.$query)->toArray(), 'title');

        self::assertSame(['Jazz à Lyon', 'Théâtre de rue'], $titles('q=lyon'), 'matches the venue city');
        self::assertSame(['Rock au Zénith'], $titles('q=z%C3%A9nith'), 'matches the venue name');
        self::assertSame(['Jazz à Lyon', 'Rock au Zénith'], $titles('category=concert'));
        self::assertSame(['Jazz à Lyon'], $titles('q=lyon&category=concert'), 'filters are combined with AND');
        self::assertSame(['Rock au Zénith'], $titles('startsAt[gte]='.urlencode((new \DateTimeImmutable('+20 days'))->format(\DATE_ATOM))));
        self::assertSame(['Théâtre de rue', 'Rock au Zénith', 'Jazz à Lyon'], $titles('order[title]=desc'));
    }

    public function testADraftIsInvisibleExceptToItsOrganizer(): void
    {
        $organizer = UserFactory::new()->organizer()->create();
        $draft = EventFactory::createOne(['organizer' => $organizer]);
        $url = '/api/events/'.$draft->getId();

        static::client()->request('GET', $url);
        self::assertResponseStatusCodeSame(404, 'existence of a draft is not revealed');

        static::clientAs(UserFactory::new()->organizer()->create())->request('GET', $url);
        self::assertResponseStatusCodeSame(404);

        static::clientAs($organizer)->request('GET', $url);
        self::assertResponseIsSuccessful();

        static::clientAs(UserFactory::new()->admin()->create())->request('GET', $url);
        self::assertResponseIsSuccessful();
    }

    public function testEventPageShowsDetails(): void
    {
        $event = EventFactory::new()->published()->startingIn(10)->create(['description' => 'Une belle soirée.']);
        TicketTypeFactory::createOne(['event' => $event, 'maxPerOrder' => 4]);

        $page = static::client()->request('GET', '/api/events/'.$event->getId())->toArray();

        self::assertSame('Une belle soirée.', $page['description']);
        self::assertSame(4, $page['ticketTypes'][0]['maxPerOrder']);
        self::assertTrue($page['ticketTypes'][0]['available']);
        self::assertArrayHasKey('address', $page['venue']);
    }

    public function testTheOrganizerIriIsTheirOwnNotMe(): void
    {
        $event = EventFactory::new()->published()->startingIn(10)->create();
        $organizer = $event->getOrganizer() ?? throw new \LogicException('Event without organizer.');

        $page = static::client()->request('GET', '/api/events/'.$event->getId(), [
            'headers' => ['Accept' => 'application/ld+json'],
        ])->toArray();

        self::assertSame('/api/users/'.$organizer->getId(), $page['organizer']['@id']);
    }
}
