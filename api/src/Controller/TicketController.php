<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\Ticket\ScanTicketRequest;
use App\Entity\Event;
use App\Entity\Order;
use App\Entity\User;
use App\Ticketing\TicketPdfRenderer;
use App\Ticketing\TicketScanner;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Non-JSON-LD endpoints around tickets: a PDF download and the door scanner.
 * Plain controllers, thin: the work is done by App\Ticketing services.
 */
final class TicketController extends AbstractController
{
    /** The PDF tickets of a paid order (same file as the e-mail attachment). */
    #[Route('/api/orders/{id}/tickets.pdf', name: 'api_order_tickets_pdf', methods: ['GET'])]
    #[IsGranted('ORDER_TICKETS', 'order')]
    public function pdf(#[MapEntity(id: 'id')] Order $order, TicketPdfRenderer $renderer): Response
    {
        if (null === $order->getPaidAt() || [] === $order->getTickets()) {
            throw new ConflictHttpException('Les billets sont disponibles une fois la commande payée.');
        }

        return new Response($renderer->render($order), Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $renderer->filename($order)),
            // Personal document: never in a shared cache.
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * Door control for an event (its organizer or an admin).
     * 200 admitted · 409 already used / cancelled · 422 other event · 404 unknown.
     */
    #[Route('/api/events/{id}/scan', name: 'api_event_scan', methods: ['POST'])]
    #[IsGranted('EVENT_MANAGE', 'event')]
    public function scan(
        #[MapEntity(id: 'id')] Event $event,
        #[MapRequestPayload] ScanTicketRequest $request,
        #[CurrentUser] User $staff,
        TicketScanner $scanner,
    ): JsonResponse {
        [$result, $ticket] = $scanner->scan($request->code, $event, $staff);

        return $this->json([
            'result' => $result->value,
            'message' => $result->message(),
            'ticket' => null === $ticket ? null : [
                'number' => $ticket->getNumber(),
                'code' => $ticket->getCode(),
                'category' => $ticket->getCategoryName(),
                'categoryColor' => $ticket->getCategoryColor(),
                'seat' => $ticket->getSeatLabel(),
                'holderName' => $ticket->getHolderName(),
                'ticketType' => $ticket->getTicketTypeLabel(),
                'orderReference' => $ticket->getOrderReference(),
                'status' => $ticket->getStatus()->value,
                'usedAt' => $ticket->getUsedAt()?->format(\DATE_ATOM),
            ],
        ], $result->httpStatus());
    }
}
