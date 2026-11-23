<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\TicketType;
use App\Repository\OrderItemRepository;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * TICKET_TYPE_DELETE: allowed to whoever may edit the event, as long as no
 * order ever referenced this ticket type (even expired ones: history is kept).
 *
 * @extends Voter<self::DELETE, TicketType>
 */
final class TicketTypeVoter extends Voter
{
    public const string DELETE = 'TICKET_TYPE_DELETE';

    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
        private readonly OrderItemRepository $orderItems,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::DELETE === $attribute && $subject instanceof TicketType;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $event = $subject->getEvent();

        return null !== $event
            && $this->accessDecisionManager->decide($token, [EventVoter::EDIT], $event)
            && 0 === $this->orderItems->count(['ticketType' => $subject]);
    }
}
