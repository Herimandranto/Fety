<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\Order;
use App\Message\SendOrderConfirmation;
use App\Ticketing\TicketPdfRenderer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Address;

/**
 * Runs in the worker: PDF rendering (QR codes, Dompdf) takes a few hundred
 * milliseconds, the payment webhook must not wait for it.
 */
#[AsMessageHandler]
final readonly class SendOrderConfirmationHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TicketPdfRenderer $pdfRenderer,
        private MailerInterface $mailer,
        #[Autowire('%env(MAILER_FROM)%')]
        private string $from,
    ) {
    }

    public function __invoke(SendOrderConfirmation $message): void
    {
        $order = $this->entityManager->find(Order::class, $message->orderId);
        if (null === $order || null === $order->getPaidAt()) {
            return; // refunded meanwhile, or never paid: nothing to send
        }

        $customer = $order->getCustomer();
        $email = (new TemplatedEmail())
            ->from(Address::create($this->from))
            ->to(new Address($customer->getEmail(), $customer->getFullName()))
            ->subject(\sprintf('Vos billets — %s (%s)', $order->getEvent()->getTitle(), $order->getReference()))
            ->htmlTemplate('emails/order_confirmation.html.twig')
            ->context(['order' => $order, 'event' => $order->getEvent()])
            ->attach($this->pdfRenderer->render($order), $this->pdfRenderer->filename($order), 'application/pdf');

        $this->mailer->send($email);
    }
}
