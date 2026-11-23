<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Class-level constraint on TicketType: the quotas of all the ticket types of
 * an event, this one included, must fit in the venue.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class WithinVenueCapacity extends Constraint
{
    public string $message = 'Capacité de la salle dépassée : {{ total }} billets pour {{ capacity }} places ({{ available }} encore disponibles).';

    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
