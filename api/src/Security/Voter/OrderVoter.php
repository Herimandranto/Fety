<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\Order;
use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 *  - ORDER_VIEW    the customer, the event's organizer (customer service), an admin
 *  - ORDER_CANCEL  the customer only (an organizer refunds, never cancels for someone)
 *  - ORDER_PAY     the customer only
 *  - ORDER_REFUND  the event's organizer or an admin (never the customer: that is a refund request)
 *  - ORDER_TICKETS the customer or an admin (the QR codes are the customer's entry rights).
 *
 * Whether the order can still be cancelled/paid/refunded (status) is the
 * workflow's business, not the voter's: a refused transition is a 422, not a 403.
 *
 * @extends Voter<string, Order>
 */
final class OrderVoter extends Voter
{
    public const string VIEW = 'ORDER_VIEW';
    public const string CANCEL = 'ORDER_CANCEL';
    public const string PAY = 'ORDER_PAY';
    public const string REFUND = 'ORDER_REFUND';
    public const string TICKETS = 'ORDER_TICKETS';

    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return \in_array($attribute, [self::VIEW, self::CANCEL, self::PAY, self::REFUND, self::TICKETS], true) && $subject instanceof Order;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }

        $isCustomer = $subject->getCustomer() === $user;
        $managesEvent = fn (): bool => $subject->getEvent()->getOrganizer() === $user
            || $this->accessDecisionManager->decide($token, ['ROLE_ADMIN']);

        return match ($attribute) {
            self::VIEW => $isCustomer || $managesEvent(),
            self::CANCEL, self::PAY => $isCustomer,
            self::REFUND => $managesEvent(),
            self::TICKETS => $isCustomer || $this->accessDecisionManager->decide($token, ['ROLE_ADMIN']),
            default => false,
        };
    }
}
