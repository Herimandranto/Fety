<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * How the tickets of a ticket type are sold.
 *
 *  - Seated:  each ticket is a numbered seat picked on the venue plan; the quota
 *             is the number of seats the organizer assigned to the ticket type.
 *  - General: general admission (fan zone, standing pit...): a plain quota,
 *             counted down as tickets are bought.
 */
enum TicketTypeKind: string
{
    case Seated = 'seated';
    case General = 'general';
}
