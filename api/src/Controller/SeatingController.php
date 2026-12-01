<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\Seating\SeatingRequest;
use App\Entity\Event;
use App\Entity\Venue;
use App\Seating\SeatingAssigner;
use App\Seating\SeatPlanQueries;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Seat plans: plain JSON (thousands of seats, no JSON-LD per seat).
 *
 *  - GET  /api/venues/{id}/plan        physical plan of a venue (public)
 *  - GET  /api/events/{id}/seat_map    plan of an event: price and availability per seat
 *  - POST /api/events/{id}/seating     the organizer assigns seated ticket types to seats
 */
final class SeatingController extends AbstractController
{
    #[Route('/api/venues/{id}/plan', name: 'api_venue_plan', methods: ['GET'])]
    public function venuePlan(#[MapEntity(id: 'id')] Venue $venue, SeatPlanQueries $plans): JsonResponse
    {
        return $this->json($plans->venuePlan($venue));
    }

    /** Taken seats change all the time: never cached. */
    #[Route('/api/events/{id}/seat_map', name: 'api_event_seat_map', methods: ['GET'])]
    #[IsGranted('EVENT_VIEW', 'event')]
    public function seatMap(#[MapEntity(id: 'id')] Event $event, SeatPlanQueries $plans): JsonResponse
    {
        if (null === $event->getVenue()) {
            throw $this->createNotFoundException();
        }

        return $this->json($plans->eventSeatMap($event), headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/api/events/{id}/seating', name: 'api_event_seating', methods: ['POST'])]
    #[IsGranted('EVENT_EDIT', 'event')]
    public function assign(
        #[MapEntity(id: 'id')] Event $event,
        #[MapRequestPayload] SeatingRequest $request,
        SeatingAssigner $assigner,
        SeatPlanQueries $plans,
    ): JsonResponse {
        if (null === $event->getVenue() || 0 === $event->getVenue()->getSeatCount()) {
            throw new UnprocessableEntityHttpException('La salle de cet événement n\'a pas de plan de places numérotées.');
        }

        $assigner->assign($event, $request->assignments);

        return $this->json($plans->eventSeatMap($event));
    }
}
