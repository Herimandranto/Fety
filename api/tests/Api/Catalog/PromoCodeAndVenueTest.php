<?php

declare(strict_types=1);

namespace App\Tests\Api\Catalog;

use App\Entity\Seat;
use App\Factory\EventFactory;
use App\Factory\PromoCodeFactory;
use App\Factory\UserFactory;
use App\Factory\VenueFactory;
use App\Factory\VenueSectionFactory;
use App\Tests\Api\ApiTestCase;

use function Zenstruck\Foundry\Persistence\repository;

final class PromoCodeAndVenueTest extends ApiTestCase
{
    public function testOrganizerManagesPromoCodesOfTheirOwnEventsOnly(): void
    {
        $organizer = UserFactory::new()->organizer()->create();
        $mine = EventFactory::new()->published()->startingIn(10)->create(['organizer' => $organizer]);
        $theirs = EventFactory::new()->published()->startingIn(10)->create();
        PromoCodeFactory::createOne(['event' => $theirs, 'code' => 'NOTMINE']);
        $client = static::clientAs($organizer);

        $client->request('POST', '/api/promo_codes', ['json' => ['event' => '/api/events/'.$mine->getId(), 'code' => 'noel-26', 'percentOff' => 15, 'maxUses' => 100]]);
        self::assertResponseStatusCodeSame(201);
        self::assertJsonContains(['code' => 'NOEL-26', 'usedCount' => 0]);

        $client->request('POST', '/api/promo_codes', ['json' => ['event' => '/api/events/'.$mine->getId(), 'code' => 'NOEL-26', 'percentOff' => 10]]);
        self::assertResponseStatusCodeSame(422, 'code unique per event');

        $client->request('POST', '/api/promo_codes', ['json' => ['event' => '/api/events/'.$theirs->getId(), 'code' => 'HACK', 'percentOff' => 100]]);
        self::assertResponseStatusCodeSame(403);

        $codes = array_column($client->request('GET', '/api/promo_codes')->toArray(), 'code');
        self::assertSame(['NOEL-26'], $codes);
    }

    public function testPromoCodesAreNotPublic(): void
    {
        static::client()->request('GET', '/api/promo_codes');
        self::assertResponseStatusCodeSame(401);

        static::clientAs(UserFactory::createOne())->request('GET', '/api/promo_codes');
        self::assertResponseStatusCodeSame(403);
    }

    public function testVenuesArePublicAndManagedByAdminsOnly(): void
    {
        static::clientAs(UserFactory::new()->organizer()->create())->request('POST', '/api/venues', ['json' => ['name' => 'Salle']]);
        self::assertResponseStatusCodeSame(403, 'venues are shared: organizers do not create them');

        $admin = UserFactory::new()->admin()->create();
        $client = static::clientAs($admin);

        $venue = $client->request('POST', '/api/venues', ['json' => [
            'name' => 'Salle Ravinala', 'address' => 'Rue Rainitovo', 'city' => 'Antananarivo', 'country' => 'MG',
            'capacity' => 800, 'latitude' => -18.91, 'longitude' => 47.52, 'stageLabel' => 'SCÈNE',
        ]])->toArray();
        self::assertResponseStatusCodeSame(201);

        static::client()->request('GET', '/api/venues?city=antana');
        self::assertJsonContains([['name' => 'Salle Ravinala']]);

        static::clientAs(UserFactory::new()->organizer()->create())->request('PATCH', '/api/venues/'.$venue['id'], [
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
            'json' => ['capacity' => 10],
        ]);
        self::assertResponseStatusCodeSame(403);

        // API Platform's test client is a shared service: log the admin in again.
        static::clientAs($admin)->request('PATCH', '/api/venues/'.$venue['id'], [
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
            'json' => ['capacity' => 900],
        ]);
        self::assertResponseIsSuccessful();
    }

    public function testAdminsDeleteVenuesNoEventUses(): void
    {
        $admin = UserFactory::new()->admin()->create();
        $free = VenueFactory::createOne();
        $used = VenueFactory::createOne();
        EventFactory::new()->startingIn(10)->create(['venue' => $used]);

        $client = static::clientAs($admin);
        $client->request('POST', '/api/venue_sections', ['json' => [
            'venue' => '/api/venues/'.$free->getId(), 'name' => 'Parterre', 'firstRow' => 'A', 'rowCount' => 2, 'seatsPerRow' => 3,
        ]]);
        self::assertResponseStatusCodeSame(201);

        static::clientAs(UserFactory::new()->organizer()->create())->request('DELETE', '/api/venues/'.$free->getId());
        self::assertResponseStatusCodeSame(403, 'venues are shared: organizers do not delete them');

        static::clientAs($admin)->request('DELETE', '/api/venues/'.$used->getId());
        self::assertResponseStatusCodeSame(403, 'an event is held there');

        static::clientAs($admin)->request('DELETE', '/api/venues/'.$free->getId());
        self::assertResponseStatusCodeSame(204);
        VenueFactory::assert()->count(1);
        VenueSectionFactory::assert()->empty();
        repository(Seat::class)->assert()->empty();
    }

    public function testVenueValidation(): void
    {
        static::clientAs(UserFactory::new()->admin()->create())->request('POST', '/api/venues', ['json' => [
            'name' => '', 'address' => 'x', 'city' => 'Paris', 'country' => 'XX', 'capacity' => 0,
        ]]);

        self::assertResponseStatusCodeSame(422);
        VenueFactory::assert()->empty();
    }
}
