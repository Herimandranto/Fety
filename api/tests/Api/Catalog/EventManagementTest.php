<?php

declare(strict_types=1);

namespace App\Tests\Api\Catalog;

use App\Entity\Order;
use App\Factory\EventFactory;
use App\Factory\TicketCategoryFactory;
use App\Factory\TicketTypeFactory;
use App\Factory\UserFactory;
use App\Factory\VenueFactory;
use App\Repository\TicketTypeRepository;
use App\Tests\Api\ApiTestCase;
use Doctrine\ORM\EntityManagerInterface;

final class EventManagementTest extends ApiTestCase
{
    public function testACustomerCannotCreateAnEvent(): void
    {
        static::clientAs(UserFactory::createOne())->request('POST', '/api/events', ['json' => $this->payload()]);

        self::assertResponseStatusCodeSame(403);
    }

    public function testAnOrganizerCreatesADraftTheyOwn(): void
    {
        $organizer = UserFactory::new()->organizer('Tana Live')->create();
        $client = static::clientAs($organizer);

        $response = $client->request('POST', '/api/events', ['json' => $this->payload([
            'organizer' => '/api/users/'.UserFactory::createOne()->getId(), // ignored: not writable
            'status' => 'published', // ignored: only the workflow changes it
        ])]);

        self::assertResponseStatusCodeSame(201);
        $data = $response->toArray();
        self::assertSame('draft', $data['status']);
        self::assertSame('Tana Live', $data['organizer']['displayName']);
        self::assertSame('festival-de-printemps', $data['slug']);
    }

    public function testDatesAreStoredInUtc(): void
    {
        $client = static::clientAs(UserFactory::new()->organizer()->create());
        $startsAt = (new \DateTimeImmutable('+30 days'))->setTime(20, 0)->setTimezone(new \DateTimeZone('+03:00'));

        $data = $client->request('POST', '/api/events', ['json' => $this->payload([
            'startsAt' => $startsAt->format(\DATE_ATOM),
            'endsAt' => $startsAt->modify('+3 hours')->format(\DATE_ATOM),
        ])])->toArray();

        self::assertResponseStatusCodeSame(201);
        self::assertSame($startsAt->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM), $data['startsAt']);
    }

    public function testAnEventMustStartInTheFuture(): void
    {
        static::clientAs(UserFactory::new()->organizer()->create())->request('POST', '/api/events', ['json' => $this->payload([
            'startsAt' => '2020-01-01T20:00:00+00:00',
            'endsAt' => '2020-01-01T23:00:00+00:00',
        ])]);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonContains(['violations' => [['propertyPath' => 'startsAt']]]);
    }

    public function testAnOrganizerCannotEditSomeoneElsesEvent(): void
    {
        $event = EventFactory::new()->published()->startingIn(10)->create();

        static::clientAs(UserFactory::new()->organizer()->create())->request('PATCH', '/api/events/'.$event->getId(), [
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
            'json' => ['title' => 'Piraté'],
        ]);

        self::assertResponseStatusCodeSame(403);
    }

    public function testPublishingRequiresTicketTypesWithinCapacity(): void
    {
        $organizer = UserFactory::new()->organizer()->create();
        $event = EventFactory::new()->startingIn(10)->create(['organizer' => $organizer, 'venue' => VenueFactory::createOne(['capacity' => 100])]);
        $client = static::clientAs($organizer);

        $client->request('POST', '/api/events/'.$event->getId().'/publish');
        self::assertResponseStatusCodeSame(422);
        self::assertJsonContains(['violations' => [['message' => 'Ajoutez au moins un type de billet avant de publier.', 'code' => 'no_ticket_type']]]);

        $category = '/api/ticket_categories/'.TicketCategoryFactory::createOne(['organizer' => $organizer, 'name' => 'Standard'])->getId();

        // Over capacity: refused by the WithinVenueCapacity constraint.
        $client->request('POST', '/api/ticket_types', ['json' => ['event' => '/api/events/'.$event->getId(), 'category' => $category, 'priceCents' => 2000, 'quota' => 150]]);
        self::assertResponseStatusCodeSame(422);
        self::assertJsonContains(['violations' => [['propertyPath' => 'quota']]]);

        $client->request('POST', '/api/ticket_types', ['json' => ['event' => '/api/events/'.$event->getId(), 'category' => $category, 'priceCents' => 2000, 'quota' => 100]]);
        self::assertResponseStatusCodeSame(201);
        self::assertJsonContains(['name' => 'Standard', 'kind' => 'general']);

        $client->request('POST', '/api/events/'.$event->getId().'/publish');
        self::assertResponseIsSuccessful();
        self::assertJsonContains(['status' => 'published']);

        $client->request('POST', '/api/events/'.$event->getId().'/publish');
        self::assertResponseStatusCodeSame(422, 'already published');
    }

    public function testAnotherOrganizerCannotAddTicketTypesToMyEvent(): void
    {
        $event = EventFactory::new()->published()->startingIn(10)->create();

        static::clientAs(UserFactory::new()->organizer()->create())->request('POST', '/api/ticket_types', [
            'json' => ['event' => '/api/events/'.$event->getId(), 'name' => 'Pirate', 'priceCents' => 0, 'quota' => 10],
        ]);

        self::assertResponseStatusCodeSame(403);
    }

    public function testQuotaCannotGoBelowTicketsAlreadySold(): void
    {
        $organizer = UserFactory::new()->organizer()->create();
        $ticketType = TicketTypeFactory::createOne(['event' => EventFactory::new()->published()->startingIn(10)->create(['organizer' => $organizer]), 'quota' => 50]);
        self::getContainer()->get(TicketTypeRepository::class)->reserve($ticketType, 30);

        static::clientAs($organizer)->request('PATCH', '/api/ticket_types/'.$ticketType->getId(), [
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
            'json' => ['quota' => 20],
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonContains(['violations' => [['propertyPath' => 'quota']]]);
    }

    public function testATicketTypeWithOrdersCannotBeDeleted(): void
    {
        $organizer = UserFactory::new()->organizer()->create();
        $event = EventFactory::new()->published()->startingIn(10)->create(['organizer' => $organizer]);
        $sold = TicketTypeFactory::createOne(['event' => $event]);
        $unsold = TicketTypeFactory::createOne(['event' => $event]);

        $order = new Order(UserFactory::createOne(), $event, 'FT-TEST0001', new \DateTimeImmutable('+15 minutes'));
        $order->addItem($sold, 1);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($order);
        $entityManager->flush();

        $client = static::clientAs($organizer);
        $client->request('DELETE', '/api/ticket_types/'.$sold->getId());
        self::assertResponseStatusCodeSame(403);

        $client->request('DELETE', '/api/ticket_types/'.$unsold->getId());
        self::assertResponseStatusCodeSame(204);
    }

    public function testCancellingRequiresAReason(): void
    {
        $organizer = UserFactory::new()->organizer()->create();
        $event = EventFactory::new()->published()->startingIn(10)->create(['organizer' => $organizer]);
        $client = static::clientAs($organizer);

        $client->request('POST', '/api/events/'.$event->getId().'/cancel', ['json' => ['reason' => '']]);
        self::assertResponseStatusCodeSame(422);

        $client->request('POST', '/api/events/'.$event->getId().'/cancel', ['json' => ['reason' => 'Artiste malade']]);
        self::assertResponseIsSuccessful();
        self::assertJsonContains(['status' => 'cancelled', 'cancellationReason' => 'Artiste malade']);

        $client->request('PATCH', '/api/events/'.$event->getId(), [
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
            'json' => ['title' => 'Trop tard'],
        ]);
        self::assertResponseStatusCodeSame(403, 'a cancelled event is frozen');
    }

    public function testOnlyDraftsCanBeDeleted(): void
    {
        $organizer = UserFactory::new()->organizer()->create();
        $published = EventFactory::new()->published()->startingIn(10)->create(['organizer' => $organizer]);
        $draft = EventFactory::new()->startingIn(10)->create(['organizer' => $organizer]);
        $client = static::clientAs($organizer);

        $client->request('DELETE', '/api/events/'.$published->getId());
        self::assertResponseStatusCodeSame(403);

        $client->request('DELETE', '/api/events/'.$draft->getId());
        self::assertResponseStatusCodeSame(204);
    }

    public function testOrganizerBackOfficeListsOwnEventsWithFigures(): void
    {
        $organizer = UserFactory::new()->organizer()->create();
        $mine = EventFactory::new()->startingIn(10)->create(['organizer' => $organizer, 'title' => 'Mon brouillon']);
        TicketTypeFactory::createOne(['event' => $mine, 'quota' => 80]);
        EventFactory::new()->published()->startingIn(10)->create(['title' => 'Pas à moi']);

        $events = static::clientAs($organizer)->request('GET', '/api/organizer/events')->toArray();

        self::assertSame(['Mon brouillon'], array_column($events, 'title'));
        self::assertSame(80, $events[0]['ticketTypes'][0]['quota']);
        self::assertSame(0, $events[0]['totalSold']);

        static::clientAs(UserFactory::createOne())->request('GET', '/api/organizer/events');
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        $startsAt = (new \DateTimeImmutable('+30 days'))->setTime(18, 0);

        return [
            'venue' => '/api/venues/'.VenueFactory::createOne(['capacity' => 500])->getId(),
            'title' => 'Festival de printemps',
            'description' => 'Trois scènes, vingt artistes.',
            'category' => 'festival',
            'startsAt' => $startsAt->format(\DATE_ATOM),
            'endsAt' => $startsAt->modify('+6 hours')->format(\DATE_ATOM),
            ...$overrides,
        ];
    }
}
