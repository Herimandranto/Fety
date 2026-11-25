<?php

declare(strict_types=1);

namespace App\Tests\Api\Payment;

use ApiPlatform\Test\Client;
use App\Entity\TicketType;
use App\Factory\UserFactory;
use App\Message\CancelCheckoutSession;
use App\Message\ProcessPaymentEvent;
use App\Message\RefundPayment;
use App\Message\SendOrderConfirmation;
use App\Message\SettleCancelledEvent;
use App\Payment\Gateway\FakeGateway;
use App\Tests\Api\Checkout\CheckoutTestCase;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;

final class PaymentTest extends CheckoutTestCase
{
    public function testDemoCheckoutThenPaymentConfirmsTheOrderAsynchronously(): void
    {
        $ticketType = self::onSale(['priceCents' => 2500]);
        $client = static::clientAs(UserFactory::createOne());
        $order = $client->request('POST', '/api/orders', ['json' => self::cart([[$ticketType, 2]])])->toArray();

        $checkout = $client->request('POST', '/api/orders/'.$order['id'].'/checkout')->toArray();
        self::assertResponseIsSuccessful();
        self::assertSame('fake', $checkout['provider']);
        self::assertStringStartsWith('http://localhost:5173/fake-checkout/fake_cs_', $checkout['url']);

        $client->request('POST', '/api/orders/'.$order['id'].'/fake-payment');
        self::assertResponseStatusCodeSame(202);
        self::assertJsonContains(['status' => 'pending']); // confirmed by the worker, not by the request

        self::assertSame([ProcessPaymentEvent::class, SendOrderConfirmation::class, SendEmailMessage::class], self::runWorker());

        $paid = $client->request('GET', '/api/orders/'.$order['id'])->toArray();
        self::assertSame('paid', $paid['status']);
        self::assertNotNull($paid['paidAt']);
        self::assertSame(2, (int) self::dbValue('SELECT COUNT(*) FROM tickets'));
        self::assertSame('paid', self::dbValue('SELECT outcome FROM payment_events'));
    }

    public function testStripeWebhookIsVerifiedAndIdempotent(): void
    {
        [$client, $order] = $this->pendingOrder();
        $payload = $this->stripeEvent('evt_1', $order['id'], 'pi_1', 5000);

        $client->request('POST', '/api/webhooks/stripe', ['body' => $payload, 'headers' => ['Stripe-Signature' => 'v1=forged']]);
        self::assertResponseStatusCodeSame(400);

        $this->postStripe($client, $payload);
        self::assertResponseIsSuccessful();
        self::assertJsonContains(['duplicate' => false]);
        self::assertSame([ProcessPaymentEvent::class, SendOrderConfirmation::class, SendEmailMessage::class], self::runWorker());

        // Stripe delivers "at least once": the same event again changes nothing.
        $this->postStripe($client, $payload);
        self::assertJsonContains(['duplicate' => true]);
        self::assertSame([], self::runWorker(), 'nothing queued for a duplicate');

        self::assertSame('paid', self::dbValue('SELECT status FROM orders'));
        self::assertSame('pi_1', self::dbValue('SELECT payment_reference FROM orders'));
        self::assertSame(1, (int) self::dbValue('SELECT COUNT(*) FROM payment_events'));
        self::assertSame(2, (int) self::dbValue('SELECT COUNT(*) FROM tickets'));
    }

    public function testIrrelevantStripeEventsAreAcknowledgedAndIgnored(): void
    {
        [$client] = $this->pendingOrder();
        $payload = json_encode(['id' => 'evt_x', 'object' => 'event', 'type' => 'customer.created', 'data' => ['object' => ['object' => 'customer', 'id' => 'cus_1']]], \JSON_THROW_ON_ERROR);

        $this->postStripe($client, $payload);

        self::assertJsonContains(['ignored' => true]);
        self::assertSame(0, (int) self::dbValue('SELECT COUNT(*) FROM payment_events'));
    }

    public function testPaymentArrivingAfterCancellationIsRefunded(): void
    {
        [$client, $order] = $this->pendingOrder();
        $client->request('POST', '/api/orders/'.$order['id'].'/checkout');
        $client->request('POST', '/api/orders/'.$order['id'].'/cancel');
        self::assertResponseIsSuccessful();
        self::assertSame([CancelCheckoutSession::class], self::runWorker(), 'the payment page is closed');

        // ...but the customer had already paid on it.
        $this->postFake($client, 'evt_late', $order['id'], 'fake_pi_late', 5000);

        self::assertSame([ProcessPaymentEvent::class, RefundPayment::class], self::runWorker());
        self::assertSame('cancelled', self::dbValue('SELECT status FROM orders'));
        self::assertSame('late_refunded', self::dbValue('SELECT outcome FROM payment_events'));
        self::assertSame(0, (int) self::dbValue('SELECT COUNT(*) FROM tickets'));
    }

    public function testWrongAmountNeverConfirmsTheOrder(): void
    {
        [$client, $order] = $this->pendingOrder();

        $this->postFake($client, 'evt_cheap', $order['id'], 'fake_pi_cheap', 1);

        self::assertSame([ProcessPaymentEvent::class, RefundPayment::class], self::runWorker());
        self::assertSame('pending', self::dbValue('SELECT status FROM orders'));
        self::assertSame('mismatch_refunded', self::dbValue('SELECT outcome FROM payment_events'));
    }

    public function testASecondPaymentOfAPaidOrderIsRefunded(): void
    {
        [$client, $order] = $this->pendingOrder();

        $this->postFake($client, 'evt_a', $order['id'], 'fake_pi_a', 5000);
        self::runWorker();
        $this->postFake($client, 'evt_b', $order['id'], 'fake_pi_b', 5000);
        self::assertSame([ProcessPaymentEvent::class, RefundPayment::class], self::runWorker());

        self::assertSame('fake_pi_a', self::dbValue('SELECT payment_reference FROM orders'));
        self::assertSame('duplicate_refunded', self::dbValue("SELECT outcome FROM payment_events WHERE external_id = 'evt_b'"));
        self::assertSame(2, (int) self::dbValue('SELECT COUNT(*) FROM tickets'), 'tickets issued once');
    }

    public function testOrganizerRefundsAPaidOrder(): void
    {
        [$client, $order, $ticketType] = $this->pendingOrder();
        $this->postFake($client, 'evt_ok', $order['id'], 'fake_pi_ok', 5000);
        self::runWorker();
        $url = '/api/orders/'.$order['id'].'/refund';

        static::clientAs(UserFactory::createOne())->request('POST', $url);
        self::assertResponseStatusCodeSame(403);

        $refunded = static::clientAs(self::organizerOf($ticketType))->request('POST', $url)->toArray();
        self::assertResponseIsSuccessful();
        self::assertSame('refunded', $refunded['status']);
        self::assertSame(0, self::sold($ticketType), 'seats back on sale');
        self::assertSame(2, (int) self::dbValue("SELECT COUNT(*) FROM tickets WHERE status = 'cancelled'"));
        self::assertSame([RefundPayment::class], self::runWorker());

        static::clientAs(self::organizerOf($ticketType))->request('POST', $url);
        self::assertResponseStatusCodeSame(422, 'refunded once');
    }

    public function testCancellingAnEventSettlesAllItsOrders(): void
    {
        [$payer, $paidOrder, $ticketType] = $this->pendingOrder();
        $this->postFake($payer, 'evt_paid', $paidOrder['id'], 'fake_pi_paid', 5000);
        self::runWorker();
        $pendingOrder = static::clientAs(UserFactory::createOne())
            ->request('POST', '/api/orders', ['json' => self::cart([[$ticketType, 1]])])
            ->toArray();

        static::clientAs(self::organizerOf($ticketType))
            ->request('POST', '/api/events/'.self::eventOf($ticketType)->getId().'/cancel', ['json' => ['reason' => 'Salle inondée']]);
        self::assertResponseIsSuccessful();

        $handled = self::runWorker();
        self::assertSame(SettleCancelledEvent::class, $handled[0]);
        self::assertContains(RefundPayment::class, $handled);

        $status = static fn (string $id): mixed => self::dbValue('SELECT status FROM orders WHERE id = ?', [$id]);
        self::assertSame('refunded', $status($paidOrder['id']));
        self::assertSame('cancelled', $status($pendingOrder['id']));
        self::assertSame(0, self::sold($ticketType));
    }

    public function testCheckoutRules(): void
    {
        $customer = UserFactory::createOne();
        $order = static::clientAs($customer)
            ->request('POST', '/api/orders', ['json' => self::cart([[self::onSale(['priceCents' => 2500]), 2]])])
            ->toArray();
        $url = '/api/orders/'.$order['id'];

        static::clientAs($customer)->request('POST', $url.'/fake-payment');
        self::assertResponseStatusCodeSame(404, 'no fake checkout opened for this order');

        static::clientAs(UserFactory::createOne())->request('POST', $url.'/checkout');
        self::assertResponseStatusCodeSame(403);

        // The test client is shared: log the customer in again.
        $client = static::clientAs($customer);
        $this->postFake($client, 'evt_paid', $order['id'], 'fake_pi_paid', 5000);
        self::runWorker();
        $client->request('POST', $url.'/checkout');
        self::assertResponseStatusCodeSame(422, 'already paid');
    }

    /**
     * Customer with a pending order of 2 × 25 €.
     *
     * @return array{Client, array<string, mixed>, TicketType}
     */
    private function pendingOrder(): array
    {
        $ticketType = self::onSale(['priceCents' => 2500]);
        $client = static::clientAs(UserFactory::createOne());
        $order = $client->request('POST', '/api/orders', ['json' => self::cart([[$ticketType, 2]])])->toArray();
        self::assertResponseStatusCodeSame(201);

        return [$client, $order, $ticketType];
    }

    private function stripeEvent(string $eventId, string $orderId, string $paymentIntent, int $amountCents): string
    {
        return json_encode([
            'id' => $eventId,
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'data' => ['object' => [
                'object' => 'checkout.session',
                'id' => 'cs_test_1',
                'payment_status' => 'paid',
                'metadata' => ['order_id' => $orderId],
                'payment_intent' => $paymentIntent,
                'amount_total' => $amountCents,
                'currency' => 'eur',
            ]],
        ], \JSON_THROW_ON_ERROR);
    }

    /** Signs like Stripe does: HMAC-SHA256 of "timestamp.payload". */
    private function postStripe(Client $client, string $payload): void
    {
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, 'whsec_test_secret');

        $client->request('POST', '/api/webhooks/stripe', [
            'body' => $payload,
            'headers' => ['Stripe-Signature' => \sprintf('t=%d,v1=%s', $timestamp, $signature), 'Content-Type' => 'application/json'],
        ]);
    }

    private function postFake(Client $client, string $eventId, string $orderId, string $paymentReference, int $amountCents): void
    {
        $body = json_encode(['id' => $eventId, 'orderId' => $orderId, 'paymentReference' => $paymentReference, 'amountCents' => $amountCents, 'currency' => 'EUR'], \JSON_THROW_ON_ERROR);
        $gateway = static::getContainer()->get(FakeGateway::class);

        $client->request('POST', '/api/webhooks/fake', [
            'body' => $body,
            'headers' => ['Fake-Signature' => $gateway->sign($body), 'Content-Type' => 'application/json'],
        ]);
        self::assertResponseIsSuccessful();
    }
}
