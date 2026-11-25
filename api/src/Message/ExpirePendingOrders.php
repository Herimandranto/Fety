<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Sent every minute by the scheduler (App\Schedule): releases the seats of
 * pending orders whose hold time is over.
 */
final readonly class ExpirePendingOrders
{
}
