<?php

declare(strict_types=1);

namespace App\Stats;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Worker side of StatsCacheInvalidator: a handled message (payment webhook,
 * expiry, refund...) may have changed orders; their dashboards are
 * invalidated once the handler is done, i.e. after its transaction.
 */
final readonly class InvalidateStatsMiddleware implements MiddlewareInterface
{
    public function __construct(
        private StatsCacheInvalidator $invalidator,
    ) {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        try {
            return $stack->next()->handle($envelope, $stack);
        } finally {
            // Messages dispatched during a web request are flushed with the response.
            if (null !== $envelope->last(ReceivedStamp::class)) {
                $this->invalidator->flush();
            }
        }
    }
}
