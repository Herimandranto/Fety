<?php

declare(strict_types=1);

namespace App\Tests\Api\Catalog;

use App\Factory\EventFactory;
use App\Factory\TicketCategoryFactory;
use App\Factory\TicketTypeFactory;
use App\Factory\UserFactory;
use App\Tests\Api\ApiTestCase;

final class TicketCategoryTest extends ApiTestCase
{
    public function testAnOrganizerCreatesCategoriesTheyOwn(): void
    {
        $organizer = UserFactory::new()->organizer()->create();
        $client = static::clientAs($organizer);

        $client->request('POST', '/api/ticket_categories', ['json' => ['name' => 'VIP', 'color' => '#F59E0B', 'organizer' => '/api/users/'.UserFactory::createOne()->getId()]]);
        self::assertResponseStatusCodeSame(201);
        self::assertJsonContains(['name' => 'VIP', 'color' => '#f59e0b', 'archived' => false]);

        $client->request('POST', '/api/ticket_categories', ['json' => ['name' => 'VIP', 'color' => '#000000']]);
        self::assertResponseStatusCodeSame(422, 'one name per organizer');
        self::assertJsonContains(['violations' => [['propertyPath' => 'name']]]);

        $client->request('POST', '/api/ticket_categories', ['json' => ['name' => 'Or', 'color' => 'gold']]);
        self::assertResponseStatusCodeSame(422);
        self::assertJsonContains(['violations' => [['propertyPath' => 'color']]]);
    }

    public function testCustomersCannotManageCategories(): void
    {
        static::clientAs(UserFactory::createOne())->request('POST', '/api/ticket_categories', ['json' => ['name' => 'VIP', 'color' => '#f59e0b']]);

        self::assertResponseStatusCodeSame(403);
    }

    public function testOrganizersOnlySeeAndEditTheirOwnCategories(): void
    {
        $me = UserFactory::new()->organizer()->create();
        $mine = TicketCategoryFactory::createOne(['organizer' => $me, 'name' => 'Or']);
        $theirs = TicketCategoryFactory::createOne(['name' => 'Argent']);
        $client = static::clientAs($me);

        $data = $client->request('GET', '/api/ticket_categories')->toArray();
        self::assertSame(['Or'], array_column($data, 'name'));

        $client->request('PATCH', '/api/ticket_categories/'.$theirs->getId(), [
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
            'json' => ['name' => 'Piraté'],
        ]);
        self::assertResponseStatusCodeSame(403);

        $client->request('PATCH', '/api/ticket_categories/'.$mine->getId(), [
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
            'json' => ['name' => 'Gold', 'color' => '#eab308'],
        ]);
        self::assertResponseIsSuccessful();
        self::assertJsonContains(['name' => 'Gold']);

        $admin = static::clientAs(UserFactory::new()->admin()->create());
        self::assertCount(2, $admin->request('GET', '/api/ticket_categories')->toArray());
    }

    public function testAUsedCategoryIsArchivedNotDeleted(): void
    {
        $organizer = UserFactory::new()->organizer()->create();
        $used = TicketCategoryFactory::createOne(['organizer' => $organizer, 'name' => 'VIP']);
        $unused = TicketCategoryFactory::createOne(['organizer' => $organizer, 'name' => 'Bronze']);
        TicketTypeFactory::createOne(['event' => EventFactory::new()->startingIn(10)->create(['organizer' => $organizer]), 'category' => $used]);
        $client = static::clientAs($organizer);

        $client->request('DELETE', '/api/ticket_categories/'.$used->getId());
        self::assertResponseStatusCodeSame(403);

        $client->request('PATCH', '/api/ticket_categories/'.$used->getId(), [
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
            'json' => ['archived' => true],
        ]);
        self::assertResponseIsSuccessful();
        self::assertSame(['Bronze'], array_column($client->request('GET', '/api/ticket_categories?archived=false')->toArray(), 'name'));

        $client->request('DELETE', '/api/ticket_categories/'.$unused->getId());
        self::assertResponseStatusCodeSame(204);
    }

    public function testATicketTypeUsesACategoryOfTheEventOrganizer(): void
    {
        $organizer = UserFactory::new()->organizer()->create();
        $event = EventFactory::new()->startingIn(10)->create(['organizer' => $organizer]);
        $client = static::clientAs($organizer);

        $client->request('POST', '/api/ticket_types', ['json' => [
            'event' => '/api/events/'.$event->getId(),
            'category' => '/api/ticket_categories/'.TicketCategoryFactory::createOne(['name' => 'Ailleurs'])->getId(),
            'priceCents' => 1000,
            'quota' => 10,
        ]]);
        self::assertResponseStatusCodeSame(422);
        self::assertJsonContains(['violations' => [['propertyPath' => 'category']]]);

        $client->request('POST', '/api/ticket_types', ['json' => [
            'event' => '/api/events/'.$event->getId(),
            'category' => '/api/ticket_categories/'.TicketCategoryFactory::createOne(['organizer' => $organizer, 'name' => 'VIP', 'color' => '#f59e0b'])->getId(),
            'name' => 'VIP — Pass 2 jours',
            'priceCents' => 19000,
            'quota' => 10,
        ]]);
        self::assertResponseStatusCodeSame(201);
        self::assertJsonContains(['name' => 'VIP — Pass 2 jours', 'category' => ['name' => 'VIP', 'color' => '#f59e0b']]);
    }

    public function testCatalogExposesTheCategoryColorAndKind(): void
    {
        $event = EventFactory::new()->published()->startingIn(10)->create();
        TicketTypeFactory::createOne(['event' => $event, 'name' => 'Fan zone', 'quota' => 2000]);

        $data = static::client()->request('GET', '/api/events/'.$event->getId())->toArray();

        self::assertSame('Fan zone', $data['ticketTypes'][0]['category']['name']);
        self::assertSame('#22c55e', $data['ticketTypes'][0]['category']['color']);
        self::assertSame('general', $data['ticketTypes'][0]['kind']);
    }
}
