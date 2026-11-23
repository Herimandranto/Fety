<?php

declare(strict_types=1);

namespace App\Enum;

enum TicketStatus: string
{
    case Valid = 'valid';
    /** Scanned at the entrance. */
    case Used = 'used';
    /** Order refunded or event cancelled. */
    case Cancelled = 'cancelled';
}
