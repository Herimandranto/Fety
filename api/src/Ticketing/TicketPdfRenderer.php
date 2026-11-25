<?php

declare(strict_types=1);

namespace App\Ticketing;

use App\Entity\Order;
use App\Enum\TicketStatus;
use Dompdf\Dompdf;
use Dompdf\Options;
use Twig\Environment;

/**
 * One A4 page per valid ticket of an order: event, holder, ticket type, QR code.
 * HTML (Twig) → PDF with Dompdf: designers edit a template, not PHP.
 */
final readonly class TicketPdfRenderer
{
    public function __construct(
        private Environment $twig,
        private QrCodeGenerator $qrCodes,
    ) {
    }

    public function render(Order $order): string
    {
        $tickets = array_values(array_filter(
            $order->getTickets(),
            static fn ($ticket): bool => TicketStatus::Valid === $ticket->getStatus(),
        ));

        $html = $this->twig->render('ticket/tickets.pdf.twig', [
            'order' => $order,
            'event' => $order->getEvent(),
            'tickets' => array_map(fn ($ticket): array => [
                'ticket' => $ticket,
                'qr' => $this->qrCodes->dataUri($ticket->getCode()),
            ], $tickets),
        ]);

        $options = (new Options())
            ->setDefaultFont('DejaVu Sans') // bundled font with €, « », accents
            ->setIsRemoteEnabled(false) // never fetch URLs found in the HTML
            ->setChroot([__DIR__]);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4');
        $dompdf->render();

        return (string) $dompdf->output();
    }

    public function filename(Order $order): string
    {
        return \sprintf('billets-%s.pdf', $order->getReference());
    }
}
