<?php

declare(strict_types=1);

namespace App\Validator;

use App\Entity\TicketType;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

final class WithinVenueCapacityValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof WithinVenueCapacity) {
            throw new UnexpectedTypeException($constraint, WithinVenueCapacity::class);
        }
        if (!$value instanceof TicketType) {
            throw new UnexpectedValueException($value, TicketType::class);
        }

        $event = $value->getEvent();
        $venue = $event?->getVenue();
        if (null === $event || null === $venue) {
            return; // NotNull on "event" reports that case
        }

        // Other ticket types of the event + this one (new or being edited).
        $others = 0;
        foreach ($event->getTicketTypes() as $ticketType) {
            if (!$ticketType->getId()->equals($value->getId())) {
                $others += $ticketType->getQuota();
            }
        }
        $total = $others + $value->getQuota();

        if ($total > $venue->getCapacity()) {
            $this->context->buildViolation($constraint->message)
                ->atPath('quota')
                ->setParameter('{{ total }}', (string) $total)
                ->setParameter('{{ capacity }}', (string) $venue->getCapacity())
                ->setParameter('{{ available }}', (string) max(0, $venue->getCapacity() - $others))
                ->addViolation();
        }
    }
}
