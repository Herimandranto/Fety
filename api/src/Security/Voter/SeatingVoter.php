<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\Seat;
use App\Entity\VenueSection;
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
 *
 * @extends Voter<string, Seat|VenueSection>
 */
final class SeatingVoter extends Voter
{
    public const string SEAT_EDIT = 'SEAT_EDIT';
    public const string SECTION_DELETE = 'VENUE_SECTION_DELETE';

    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
        private readonly EventSeatRepository $eventSeats,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return (self::SEAT_EDIT === $attribute && $subject instanceof Seat)
            || (self::SECTION_DELETE === $attribute && $subject instanceof VenueSection);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        if (!$this->accessDecisionManager->decide($token, ['ROLE_ADMIN'])) {
            return false;
        }

        $used = $subject instanceof Seat ? $this->eventSeats->isSeatUsed($subject) : $this->eventSeats->isSectionUsed($subject);
        if ($used) {
            $vote?->addReason('Utilisé par le plan d\'un événement.');
        }

        return !$used;
    }
}
