<?php

declare(strict_types=1);

namespace App\Tests\Api\Ticket;

use App\Entity\TicketType;
use App\Entity\User;
use App\Factory\UserFactory;
use App\Message\SendOrderConfirmation;
use App\Tests\Api\Checkout\CheckoutTestCase;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Mime\Email;

final class TicketTest extends CheckoutTestCase
{
    public function testPaidOrderSendsTheTicketsByEmailAsPdf(): void
    {
        $customer = UserFactory::createOne(['email' => 'rado@example.com', 'firstName' => 'Rado']);
        $order = $this->paidOrder($customer, self::onSale(['priceCents' => 0, 'name' => 'Invitation']), 2);

        self::assertSame([SendOrderConfirmation::class, SendEmailMessage::class], self::runWorker());

        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        \assert($email instanceof Email);
        self::assertEmailAddressContains($email, 'To', 'rado@example.com');
        self::assertEmailHeaderSame($email, 'Subject', \sprintf('Vos billets — %s (%s)', $order['event']['title'], $order['reference']));
        self::assertEmailHtmlBodyContains($email, 'Vos billets sont prêts, Rado');
        self::assertEmailHtmlBodyContains($email, '2 × Invitation');
        self::assertEmailAttachmentCount($email, 1);

        $pdf = $email->getAttachments()[0];
        self::assertSame('billets-'.$order['reference'].'.pdf', $pdf->getFilename());
        self::assertStringStartsWith('%PDF-', $pdf->getBody());
    }

    public function testTheCustomerDownloadsTheirPdfTickets(): void
    {
        $customer = UserFactory::createOne();
        $ticketType = self::onSale(['priceCents' => 0]);
        $order = $this->paidOrder($customer, $ticketType, 1);
        $url = '/api/orders/'.$order['id'].'/tickets.pdf';

        $response = static::clientAs($customer)->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        self::assertStringContainsString('billets-'.$order['reference'].'.pdf', (string) $response->getHeaders()['content-disposition'][0]);
        self::assertStringStartsWith('%PDF-', $response->getContent());

        static::clientAs(UserFactory::createOne())->request('GET', $url);
        self::assertResponseStatusCodeSame(403);

        static::clientAs(self::organizerOf($ticketType))->request('GET', $url);
        self::assertResponseStatusCodeSame(403, 'the organizer sees the order, not the QR codes');
    }

    public function testNoPdfBeforePayment(): void
    {
        $customer = UserFactory::createOne();
        $order = static::clientAs($customer)
            ->request('POST', '/api/orders', ['json' => self::cart([[self::onSale(), 1]])])
            ->toArray();

        static::clientAs($customer)->request('GET', '/api/orders/'.$order['id'].'/tickets.pdf');

        self::assertResponseStatusCodeSame(409);
    }

    public function testMyTicketsListsOnlyMine(): void
    {
        $me = UserFactory::createOne(['firstName' => 'Lova', 'lastName' => 'Rakoto']);
        $ticketType = self::onSale(['priceCents' => 0, 'name' => 'Fosse']);
        $this->paidOrder($me, $ticketType, 2);
        $this->paidOrder(UserFactory::createOne(), $ticketType, 1);

        $tickets = static::clientAs($me)->request('GET', '/api/me/tickets')->toArray();

        self::assertResponseIsSuccessful();
        self::assertCount(2, $tickets);
        self::assertSame('Fosse', $tickets[0]['ticketTypeLabel']);
        self::assertSame('Lova Rakoto', $tickets[0]['holderName']);
        self::assertSame('valid', $tickets[0]['status']);
        self::assertSame(self::eventOf($ticketType)->getTitle(), $tickets[0]['event']['title']);
        self::assertMatchesRegularExpression('/^[0-9A-F]{20}$/', $tickets[0]['code']);
    }

    public function testTicketsAreNumberedSequentiallyPerEventWhateverTheCategory(): void
    {
        $vip = self::onSale(['priceCents' => 0, 'name' => 'VIP']);
        $fanZone = self::onSale(['priceCents' => 0, 'name' => 'Fan zone', 'event' => self::eventOf($vip)]);
        $otherEvent = self::onSale(['priceCents' => 0]);
        $me = UserFactory::createOne();

        $this->paidOrder($me, $vip, 2);
        $this->paidOrder(UserFactory::createOne(), $fanZone, 3);
        $this->paidOrder(UserFactory::createOne(), $otherEvent, 1);

        $numbers = static fn (TicketType $tt): array => array_map('intval', self::getContainer()->get('doctrine.dbal.default_connection')
            ->fetchFirstColumn('SELECT number FROM tickets WHERE event_id = ? ORDER BY number', [self::eventOf($tt)->getId()->toRfc4122()]));

        self::assertSame([1, 2, 3, 4, 5], $numbers($vip));
        self::assertSame([1], $numbers($otherEvent));

        $tickets = static::clientAs($me)->request('GET', '/api/me/tickets')->toArray();
        self::assertEqualsCanonicalizing([1, 2], array_column($tickets, 'number'));
        self::assertSame('VIP', $tickets[0]['categoryName']);
    }

    public function testDoorScanAdmitsATicketOnlyOnce(): void
    {
        $ticketType = self::onSale(['priceCents' => 0, 'name' => 'VIP']);
        $this->paidOrder(UserFactory::createOne(['firstName' => 'Mialy', 'lastName' => 'R.']), $ticketType, 1);
        $code = (string) self::dbValue('SELECT code FROM tickets');
        $staff = static::clientAs(self::organizerOf($ticketType));
        $scanUrl = '/api/events/'.self::eventOf($ticketType)->getId().'/scan';

        $staff->request('POST', $scanUrl, ['json' => ['code' => ' '.strtolower($code).' ']]);
        self::assertResponseStatusCodeSame(200);
        self::assertJsonContains(['result' => 'admitted', 'ticket' => ['number' => 1, 'holderName' => 'Mialy R.', 'ticketType' => 'VIP', 'category' => 'VIP', 'categoryColor' => '#f59e0b']]);

        // Same QR code shown again (screenshot shared with a friend...).
        $staff->request('POST', $scanUrl, ['json' => ['code' => $code]]);
        self::assertResponseStatusCodeSame(409);
        self::assertJsonContains(['result' => 'already_used', 'ticket' => ['status' => 'used']]);
        self::assertNotNull(self::dbValue('SELECT scanned_by_id FROM tickets'));
    }

    public function testDoorScanRefusals(): void
    {
        $ticketType = self::onSale(['priceCents' => 0]);
        $otherEvent = self::onSale(['priceCents' => 0]);
        $this->paidOrder(UserFactory::createOne(), $otherEvent, 1);
        $otherCode = (string) self::dbValue('SELECT code FROM tickets');
        $scanUrl = '/api/events/'.self::eventOf($ticketType)->getId().'/scan';
        $staff = static::clientAs(self::organizerOf($ticketType));

        $staff->request('POST', $scanUrl, ['json' => ['code' => 'NOPE']]);
        self::assertResponseStatusCodeSame(404);
        self::assertJsonContains(['result' => 'unknown']);

        $staff->request('POST', $scanUrl, ['json' => ['code' => $otherCode]]);
        self::assertResponseStatusCodeSame(422);
        self::assertJsonContains(['result' => 'wrong_event', 'ticket' => null]);

        $staff->request('POST', $scanUrl, ['json' => ['code' => '']]);
        self::assertResponseStatusCodeSame(422, 'validation');

        static::clientAs(UserFactory::createOne())->request('POST', $scanUrl, ['json' => ['code' => $otherCode]]);
        self::assertResponseStatusCodeSame(403, 'only the event staff scans');
    }

    public function testRefundedTicketsAreRefusedAtTheDoor(): void
    {
        $ticketType = self::onSale(['priceCents' => 0]);
        $order = $this->paidOrder(UserFactory::createOne(), $ticketType, 1);
        $code = (string) self::dbValue('SELECT code FROM tickets');
        $organizer = self::organizerOf($ticketType);

        static::clientAs($organizer)->request('POST', '/api/orders/'.$order['id'].'/refund');
        self::assertResponseIsSuccessful();

        static::clientAs($organizer)->request('POST', '/api/events/'.self::eventOf($ticketType)->getId().'/scan', ['json' => ['code' => $code]]);
        self::assertResponseStatusCodeSame(409);
        self::assertJsonContains(['result' => 'cancelled']);
    }

    /**
     * A free order is paid at once: quickest way to get real tickets.
     *
     * @return array<string, mixed>
     */
    private function paidOrder(User $customer, TicketType $ticketType, int $quantity): array
    {
        self::assertSame(0, $ticketType->getPriceCents(), 'use a free ticket type');
        $order = static::clientAs($customer)
            ->request('POST', '/api/orders', ['json' => self::cart([[$ticketType, $quantity]])])
            ->toArray();
        self::assertSame('paid', $order['status']);

        return $order;
    }
}
