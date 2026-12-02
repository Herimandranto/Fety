<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\Seat;
use App\Entity\Venue;
use App\Entity\VenueSection;
use App\Repository\EventRepository;
use App\Repository\EventSeatRepository;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Venue plans are shared and managed by admins only. Once an event plan uses
 * a seat, the layout is frozen: tickets and holds point at those seats.
 *
 *  - SEAT_EDIT             admin, seat not used by any event plan
 *  - VENUE_SECTION_DELETE  admin, no seat of the block used by any event plan
 *  - VENUE_DELETE          admin, no event (draft, past or cancelled included) at the venue
 *
 * @extends Voter<string, Seat|VenueSection|Venue>
 */
final class SeatingVoter extends Voter
{
    public const string SEAT_EDIT = 'SEAT_EDIT';
    public const string SECTION_DELETE = 'VENUE_SECTION_DELETE';
    public const string VENUE_DELETE = 'VENUE_DELETE';

    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
        private readonly EventSeatRepository $eventSeats,
        private readonly EventRepository $events,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return (self::SEAT_EDIT === $attribute && $subject instanceof Seat)
            || (self::SECTION_DELETE === $attribute && $subject instanceof VenueSection)
            || (self::VENUE_DELETE === $attribute && $subject instanceof Venue);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        if (!$this->accessDecisionManager->decide($token, ['ROLE_ADMIN'])) {
            return false;
        }

        $used = match (true) {
            $subject instanceof Seat => $this->eventSeats->isSeatUsed($subject),
            $subject instanceof VenueSection => $this->eventSeats->isSectionUsed($subject),
            default => $this->events->count(['venue' => $subject]) > 0,
        };
        if ($used) {
            $vote?->addReason($subject instanceof Venue ? 'Salle utilisée par un événement.' : 'Utilisé par le plan d\'un événement.');
        }

        return !$used;
    }
}
