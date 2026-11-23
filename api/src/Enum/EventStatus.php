<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Places of the "event_publishing" workflow (config/packages/workflow.yaml).
 */
enum EventStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Cancelled = 'cancelled';
    case Completed = 'completed';
}
