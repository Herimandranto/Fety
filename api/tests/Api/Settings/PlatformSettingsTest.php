<?php

declare(strict_types=1);

namespace App\Tests\Api\Settings;

use App\Entity\Event;
use App\Factory\EventFactory;
use App\Factory\PromoCodeFactory;
use App\Factory\TicketCategoryFactory;
use App\Factory\UserFactory;
use App\Factory\VenueFactory;
use App\Tests\Api\Checkout\CheckoutTestCase;

use function Zenstruck\Foundry\Persistence\refresh;

final class PlatformSettingsTest extends CheckoutTestCase
{
    public function testEveryoneReadsTheSettingsOnlyAdminsChangeThem(): void
    {
        static::client()->request('GET', '/api/settings');
        self::assertResponseIsSuccessful();
        self::assertJsonContains(['currency' => 'EUR', 'currencies' => [
            ['code' => 'EUR', 'symbol' => '€'], ['code' => 'MGA', 'symbol' => 'Ar'], ['code' => 'USD', 'symbol' => '$'],
        ]]);

        static::client()->request('PATCH', '/api/settings', self::merge(['currency' => 'MGA']));
        self::assertResponseStatusCodeSame(401);

        static::clientAs(UserFactory::new()->organizer()->create())->request('PATCH', '/api/settings', self::merge(['currency' => 'MGA']));
        self::assertResponseStatusCodeSame(403, 'the currency is a platform decision');

        $admin = UserFactory::new()->admin()->create();
        static::clientAs($admin)->request('PATCH', '/api/settings', self::merge(['currency' => 'JPY']));
        self::assertResponseStatusCodeSame(422, 'only the supported currencies');

        static::clientAs($admin)->request('PATCH', '/api/settings', self::merge(['currency' => 'mga']));
        self::assertResponseIsSuccessful();
        self::assertJsonContains(['currency' => 'MGA']);

        static::client()->request('GET', '/api/settings');
        self::assertJsonContains(['currency' => 'MGA']);
    }

    public function testChangingTheCurrencyMovesTheEventsWithoutOrders(): void
    {
        $draft = EventFactory::createOne(['currency' => 'EUR']);
        $sold = self::onSale();
        static::clientAs(UserFactory::createOne())->request('POST', '/api/orders', ['json' => self::cart([[$sold, 1]])]);
        self::assertResponseStatusCodeSame(201);

        static::clientAs(UserFactory::new()->admin()->create())->request('PATCH', '/api/settings', self::merge(['currency' => 'MGA']));

        self::assertResponseIsSuccessful();
        self::assertJsonContains(['currency' => 'MGA', 'switchedEvents' => 1, 'keptEvents' => 1]);
        self::assertSame('MGA', refresh($draft)->getCurrency());
        $soldEvent = $sold->getEvent();
        \assert($soldEvent instanceof Event);
        self::assertSame('EUR', refresh($soldEvent)->getCurrency(), 'its buyers paid in euros');
    }

    public function testNewEventsSellInThePlatformCurrencyWithWholeAriary(): void
    {
        static::clientAs(UserFactory::new()->admin()->create())->request('PATCH', '/api/settings', self::merge(['currency' => 'MGA']));
        $organizer = UserFactory::new()->organizer()->create();
        $startsAt = (new \DateTimeImmutable('+30 days'))->setTime(18, 0);

        $event = static::clientAs($organizer)->request('POST', '/api/events', ['json' => [
            'venue' => '/api/venues/'.VenueFactory::createOne(['capacity' => 500])->getId(),
            'title' => 'Concert à Mahamasina',
            'description' => 'Une soirée en ariary.',
            'category' => 'concert',
            'startsAt' => $startsAt->format(\DATE_ATOM),
            'endsAt' => $startsAt->modify('+3 hours')->format(\DATE_ATOM),
            'currency' => 'USD', // ignored: not writable by organizers
        ]])->toArray();
        self::assertResponseStatusCodeSame(201);
        self::assertSame('MGA', $event['currency']);

        $category = TicketCategoryFactory::createOne(['organizer' => $organizer]);
        $ticketType = ['event' => '/api/events/'.$event['id'], 'category' => '/api/ticket_categories/'.$category->getId(), 'name' => 'Standard', 'kind' => 'general', 'quota' => 100, 'priceCents' => 2500050];
        static::clientAs($organizer)->request('POST', '/api/ticket_types', ['json' => $ticketType]);
        self::assertResponseStatusCodeSame(422, 'no subunit for the ariary');
        self::assertJsonContains(['violations' => [['propertyPath' => 'priceCents']]]);

        static::clientAs($organizer)->request('POST', '/api/ticket_types', ['json' => ['priceCents' => 2500000] + $ticketType]);
        self::assertResponseStatusCodeSame(201);
    }

    public function testPromoDiscountsStayInWholeAriary(): void
    {
        $ticketType = self::onSale(['event' => EventFactory::new()->published()->startingIn(10)->with(['currency' => 'MGA']), 'priceCents' => 3333300]);
        $event = $ticketType->getEvent();
        \assert($event instanceof Event);
        PromoCodeFactory::createOne(['event' => $event, 'code' => 'TANA15', 'percentOff' => 15]);

        static::clientAs(UserFactory::createOne())->request('POST', '/api/orders', ['json' => self::cart([[$ticketType, 1]], 'TANA15')]);

        self::assertResponseStatusCodeSame(201);
        // 15 % of 33 333 Ar = 4 999,95 Ar, rounded down to 4 999 Ar.
        self::assertJsonContains(['currency' => 'MGA', 'discountCents' => 499900, 'totalCents' => 2833400]);
    }

    /**
     * @param array<string, mixed> $json
     *
     * @return array{headers: array<string, string>, json: array<string, mixed>}
     */
    private static function merge(array $json): array
    {
        return ['headers' => ['Content-Type' => 'application/merge-patch+json'], 'json' => $json];
    }
}
