<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\Event;
use App\Entity\User;
use App\Enum\EventStatus;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Who may do what with an event.
 *
 *  - EVENT_VIEW   anyone for a non-draft event; drafts: their organizer or an admin
 *  - EVENT_EDIT   organizer or admin, while the event is a draft or published
 *  - EVENT_DELETE organizer or admin, drafts only (a published event is cancelled, never deleted)
 *  - EVENT_MANAGE organizer or admin: publish/cancel, sales figures, ticket scanning
 *
 * @extends Voter<string, Event>
 */
final class EventVoter extends Voter
{
    public const string VIEW = 'EVENT_VIEW';
    public const string EDIT = 'EVENT_EDIT';
    public const string DELETE = 'EVENT_DELETE';
    public const string MANAGE = 'EVENT_MANAGE';

    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return \in_array($attribute, [self::VIEW, self::EDIT, self::DELETE, self::MANAGE], true)
            && $subject instanceof Event;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $isManager = $this->isOrganizerOrAdmin($subject, $token);

        return match ($attribute) {
            self::VIEW => EventStatus::Draft !== $subject->getStatus() || $isManager,
            self::EDIT => $isManager && \in_array($subject->getStatus(), [EventStatus::Draft, EventStatus::Published], true),
            self::DELETE => $isManager && EventStatus::Draft === $subject->getStatus(),
            self::MANAGE => $isManager,
            default => false,
        };
    }

    private function isOrganizerOrAdmin(Event $event, TokenInterface $token): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }

        if ($this->accessDecisionManager->decide($token, ['ROLE_ADMIN'])) {
            return true;
        }

        return $event->getOrganizer()?->getId()->equals($user->getId()) ?? false;
    }
}
