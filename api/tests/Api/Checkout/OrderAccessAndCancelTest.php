<?php

declare(strict_types=1);

namespace App\Tests\Api\Checkout;

use App\Factory\PromoCodeFactory;
use App\Factory\UserFactory;

final class OrderAccessAndCancelTest extends CheckoutTestCase
{
    public function testCustomerCancelsAPendingOrderAndSeatsGoBackOnSale(): void
    {
        $ticketType = self::onSale(['quota' => 5]);
        PromoCodeFactory::createOne(['event' => $ticketType->getEvent(), 'code' => 'AMIS', 'maxUses' => 10]);
        $client = static::clientAs(UserFactory::createOne());

        $order = $client->request('POST', '/api/orders', ['json' => self::cart([[$ticketType, 3]], 'AMIS')])->toArray();
        self::assertSame(3, self::sold($ticketType));

        $cancelled = $client->request('POST', '/api/orders/'.$order['id'].'/cancel')->toArray();

        self::assertResponseIsSuccessful();
        self::assertSame('cancelled', $cancelled['status']);
        self::assertSame(0, self::sold($ticketType));
        self::assertSame(0, (int) self::dbValue('SELECT used_count FROM promo_codes'));

        // Cancelling twice must not release the seats twice.
        $client->request('POST', '/api/orders/'.$order['id'].'/cancel');
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, self::sold($ticketType));

        // The customer may now order again for this event.
        $client->request('POST', '/api/orders', ['json' => self::cart([[$ticketType, 1]])]);
        self::assertResponseStatusCodeSame(201);
    }

    public function testOnlyTheCustomerCanCancel(): void
    {
        $ticketType = self::onSale();
        $order = static::clientAs(UserFactory::createOne())
            ->request('POST', '/api/orders', ['json' => self::cart([[$ticketType, 1]])])
            ->toArray();

        static::clientAs(UserFactory::createOne())->request('POST', '/api/orders/'.$order['id'].'/cancel');
        self::assertResponseStatusCodeSame(403);

        static::clientAs(self::organizerOf($ticketType))->request('POST', '/api/orders/'.$order['id'].'/cancel');
        self::assertResponseStatusCodeSame(403);

        self::assertSame(1, self::sold($ticketType));
    }

    public function testWhoCanReadAnOrder(): void
    {
        $ticketType = self::onSale();
        $customer = UserFactory::createOne();
        $order = static::clientAs($customer)
            ->request('POST', '/api/orders', ['json' => self::cart([[$ticketType, 1]])])
            ->toArray();
        $url = '/api/orders/'.$order['id'];

        static::clientAs($customer)->request('GET', $url);
        self::assertResponseIsSuccessful();

        static::clientAs(self::organizerOf($ticketType))->request('GET', $url);
        self::assertResponseIsSuccessful();

        static::clientAs(UserFactory::new()->admin()->create())->request('GET', $url);
        self::assertResponseIsSuccessful();

        static::clientAs(UserFactory::createOne())->request('GET', $url);
        self::assertResponseStatusCodeSame(403);

        static::clientAs(UserFactory::new()->organizer()->create())->request('GET', $url);
        self::assertResponseStatusCodeSame(403, 'another organizer');
    }

    public function testMyOrdersListsOnlyMineNewestFirst(): void
    {
        $first = self::onSale();
        $second = self::onSale();
        $me = UserFactory::createOne();

        static::clientAs(UserFactory::createOne())->request('POST', '/api/orders', ['json' => self::cart([[$first, 1]])]);
        $client = static::clientAs($me);
        $older = $client->request('POST', '/api/orders', ['json' => self::cart([[$first, 1]])])->toArray();
        usleep(1000);
        $newer = $client->request('POST', '/api/orders', ['json' => self::cart([[$second, 2]])])->toArray();

        $list = $client->request('GET', '/api/me/orders')->toArray();

        self::assertResponseIsSuccessful();
        self::assertSame([$newer['reference'], $older['reference']], array_column($list, 'reference'));
    }
}
