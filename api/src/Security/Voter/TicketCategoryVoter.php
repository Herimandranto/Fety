<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\TicketCategory;
use App\Entity\User;
use App\Repository\TicketTypeRepository;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 *  - TICKET_CATEGORY_EDIT   its organizer or an admin
 *  - TICKET_CATEGORY_DELETE same, and no ticket type uses it (archive it instead).
 *
 * @extends Voter<string, TicketCategory>
 */
final class TicketCategoryVoter extends Voter
{
    public const string EDIT = 'TICKET_CATEGORY_EDIT';
    public const string DELETE = 'TICKET_CATEGORY_DELETE';

    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
        private readonly TicketTypeRepository $ticketTypes,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return \in_array($attribute, [self::EDIT, self::DELETE], true) && $subject instanceof TicketCategory;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }

        $isOwner = $this->accessDecisionManager->decide($token, ['ROLE_ADMIN'])
            || ($subject->getOrganizer()?->getId()->equals($user->getId()) ?? false);

        return match ($attribute) {
            self::EDIT => $isOwner,
            self::DELETE => $isOwner && 0 === $this->ticketTypes->count(['category' => $subject]),
            default => false,
        };
    }
}
