<?php

declare(strict_types=1);

namespace App\Tests\Api\Checkout;

use App\Factory\EventFactory;
use App\Factory\PromoCodeFactory;
use App\Factory\TicketTypeFactory;
use App\Factory\UserFactory;

final class PlaceOrderTest extends CheckoutTestCase
{
    public function testCustomerPlacesAnOrderAndSeatsAreHeld(): void
    {
        $vip = self::onSale(['name' => 'VIP', 'priceCents' => 9000]);
        $standard = self::onSale(['event' => $vip->getEvent(), 'name' => 'Standard', 'priceCents' => 2500]);

        $before = new \DateTimeImmutable();
        $order = static::clientAs(UserFactory::createOne())
            ->request('POST', '/api/orders', ['json' => self::cart([[$vip, 1], [$standard, 2]])])
            ->toArray();

        self::assertResponseStatusCodeSame(201);
        self::assertSame('pending', $order['status']);
        self::assertMatchesRegularExpression('/^FT-[2-9A-HJKMNP-Z]{8}$/', $order['reference']);
        self::assertSame(14000, $order['subtotalCents']);
        self::assertSame(14000, $order['totalCents']);
        self::assertSame('EUR', $order['currency']);
        self::assertSame(self::eventOf($vip)->getTitle(), $order['event']['title']);
        self::assertSame(['VIP', 'Standard'], array_column($order['items'], 'label'));
        self::assertSame(5000, $order['items'][1]['lineTotalCents']);

        $holdMinutes = (new \DateTimeImmutable($order['expiresAt']))->getTimestamp() - $before->getTimestamp();
        self::assertEqualsWithDelta(15 * 60, $holdMinutes, 5, 'seats held 15 minutes');

        self::assertSame(1, self::sold($vip));
        self::assertSame(2, self::sold($standard));
        self::assertArrayNotHasKey('customer', $order);
    }

    public function testPricesComeFromTheServerNotFromTheClient(): void
    {
        $ticketType = self::onSale(['priceCents' => 5000]);
        $body = self::cart([[$ticketType, 1]]);
        $body['totalCents'] = 1;
        $body['items'][0]['unitPriceCents'] = 1;

        $order = static::clientAs(UserFactory::createOne())->request('POST', '/api/orders', ['json' => $body])->toArray();

        self::assertResponseStatusCodeSame(201);
        self::assertSame(5000, $order['totalCents']);
    }

    public function testPromoCodeIsAppliedAndItsUseCounted(): void
    {
        $ticketType = self::onSale(['priceCents' => 3333]);
        $promo = PromoCodeFactory::createOne(['event' => $ticketType->getEvent(), 'code' => 'NOEL20', 'percentOff' => 20, 'maxUses' => 1]);

        $order = static::clientAs(UserFactory::createOne())
            ->request('POST', '/api/orders', ['json' => self::cart([[$ticketType, 3]], ' noel20 ')])
            ->toArray();

        self::assertResponseStatusCodeSame(201);
        self::assertSame(9999, $order['subtotalCents']);
        self::assertSame(1999, $order['discountCents'], 'rounded down');
        self::assertSame(8000, $order['totalCents']);
        self::assertSame('NOEL20', $order['promoCode']);
        self::assertSame(1, (int) self::dbValue('SELECT used_count FROM promo_codes WHERE id = ?', [$promo->getId()->toRfc4122()]));

        // maxUses reached: the next customer is refused.
        static::clientAs(UserFactory::createOne())->request('POST', '/api/orders', ['json' => self::cart([[$ticketType, 1]], 'NOEL20')]);
        self::assertResponseStatusCodeSame(422);
        self::assertJsonContains(['violations' => [['propertyPath' => 'promoCode']]]);
    }

    public function testUnknownPromoCodeIsRejectedAndNothingIsReserved(): void
    {
        $ticketType = self::onSale();

        static::clientAs(UserFactory::createOne())->request('POST', '/api/orders', ['json' => self::cart([[$ticketType, 1]], 'NOPE')]);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonContains(['violations' => [['propertyPath' => 'promoCode', 'message' => 'Code promo invalide ou expiré.']]]);
        self::assertSame(0, self::sold($ticketType));
    }

    public function testCannotBuyMoreThanTheRemainingSeats(): void
    {
        $ticketType = self::onSale(['name' => 'Fosse', 'quota' => 3]);

        static::clientAs(UserFactory::createOne())->request('POST', '/api/orders', ['json' => self::cart([[$ticketType, 4]])]);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonContains(['violations' => [[
            'propertyPath' => 'items[0].quantity',
            'message' => 'Il ne reste que 3 place(s) en « Fosse ».',
        ]]]);
        self::assertSame(0, self::sold($ticketType));
    }

    public function testTheWholeCartIsRolledBackWhenOneLineFails(): void
    {
        $available = self::onSale(['quota' => 100]);
        $almostSoldOut = self::onSale(['event' => $available->getEvent(), 'quota' => 2, 'maxPerOrder' => 10]);

        static::clientAs(UserFactory::createOne())
            ->request('POST', '/api/orders', ['json' => self::cart([[$available, 2], [$almostSoldOut, 5]])]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, self::sold($available), 'the first line was reserved, then rolled back');
        self::assertSame(0, (int) self::dbValue('SELECT COUNT(*) FROM orders'));
    }

    public function testMaxPerOrderCannotBeBypassedBySplittingLines(): void
    {
        $ticketType = self::onSale(['maxPerOrder' => 4]);

        static::clientAs(UserFactory::createOne())
            ->request('POST', '/api/orders', ['json' => self::cart([[$ticketType, 3], [$ticketType, 3]])]);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonContains(['violations' => [['propertyPath' => 'items[0].quantity']]]);
    }

    public function testOnlyTicketsOnSaleCanBeBought(): void
    {
        $draft = TicketTypeFactory::createOne(['event' => EventFactory::new()->startingIn(10)]);
        $notYet = self::onSale(['salesStartAt' => new \DateTimeImmutable('+1 day')]);
        $past = TicketTypeFactory::createOne(['event' => EventFactory::new()->published()->startingIn(-1)]);
        $client = static::clientAs(UserFactory::createOne());

        foreach ([$draft, $notYet, $past] as $ticketType) {
            $client->request('POST', '/api/orders', ['json' => self::cart([[$ticketType, 1]])]);
            self::assertResponseStatusCodeSame(422);
            self::assertJsonContains(['violations' => [['propertyPath' => 'items[0].ticketType']]]);
        }
    }

    public function testAnOrderConcernsASingleEvent(): void
    {
        $a = self::onSale();
        $b = self::onSale();

        static::clientAs(UserFactory::createOne())->request('POST', '/api/orders', ['json' => self::cart([[$a, 1], [$b, 1]])]);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonContains(['violations' => [['propertyPath' => 'items[1].ticketType']]]);
    }

    public function testInvalidCartsAreRejectedByValidation(): void
    {
        $ticketType = self::onSale();
        $client = static::clientAs(UserFactory::createOne());

        $client->request('POST', '/api/orders', ['json' => ['items' => []]]);
        self::assertResponseStatusCodeSame(422);

        $client->request('POST', '/api/orders', ['json' => self::cart([[$ticketType, 0]])]);
        self::assertResponseStatusCodeSame(422);
        self::assertJsonContains(['violations' => [['propertyPath' => 'items[0].quantity']]]);

        $client->request('POST', '/api/orders', ['json' => ['items' => [['ticketType' => '/api/ticket_types/01930000-0000-7000-8000-000000000000', 'quantity' => 1]]]]);
        self::assertResponseStatusCodeSame(400);
    }

    public function testOnePendingOrderPerEventAndCustomer(): void
    {
        $ticketType = self::onSale();
        $client = static::clientAs(UserFactory::createOne());

        $client->request('POST', '/api/orders', ['json' => self::cart([[$ticketType, 1]])]);
        self::assertResponseStatusCodeSame(201);

        $client->request('POST', '/api/orders', ['json' => self::cart([[$ticketType, 1]])]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame(1, self::sold($ticketType));
    }

    public function testFreeOrderIsConfirmedAtOnceWithItsTickets(): void
    {
        $free = self::onSale(['priceCents' => 0]);

        $order = static::clientAs(UserFactory::createOne())
            ->request('POST', '/api/orders', ['json' => self::cart([[$free, 2]])])
            ->toArray();

        self::assertResponseStatusCodeSame(201);
        self::assertSame('paid', $order['status']);
        self::assertNotNull($order['paidAt']);
        self::assertSame(2, (int) self::dbValue('SELECT COUNT(*) FROM tickets'));
    }

    public function testAnonymousVisitorsMustLogIn(): void
    {
        static::client()->request('POST', '/api/orders', ['json' => self::cart([[self::onSale(), 1]])]);

        self::assertResponseStatusCodeSame(401);
    }
}
