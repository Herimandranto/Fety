<?php

declare(strict_types=1);

namespace App;

use App\Message\ExpirePendingOrders;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule as SymfonySchedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Recurring jobs, run by the worker: messenger:consume scheduler_default.
 * Inspect with: bin/console debug:scheduler.
 */
#[AsSchedule]
final readonly class Schedule implements ScheduleProviderInterface
{
    public function __construct(
        private CacheInterface $cache,
    ) {
    }

    public function getSchedule(): SymfonySchedule
    {
        return (new SymfonySchedule())
            ->stateful($this->cache) // a restarted worker catches up on missed runs...
            ->processOnlyLastMissedRun(true) // ...but runs each job once, not once per missed minute
            ->add(
                // Seats held by unpaid orders go back on sale.
                RecurringMessage::every('1 minute', new ExpirePendingOrders()),
                // Purge expired / revoked refresh tokens.
                RecurringMessage::cron('30 3 * * *', new RunCommandMessage('gesdinet:jwt:clear')),
            );
    }
}
