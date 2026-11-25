<?php

declare(strict_types=1);

namespace App\Payment;

use App\Message\ProcessPaymentEvent;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Psr\Clock\ClockInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Records a payment notification and queues its processing — atomically.
 *
 * The insert and the queued message share ONE transaction (the async
 * transport is a table of the same database): either both exist or neither,
 * so a notification can never be recorded and then forgotten.
 *
 * The webhook endpoint answers as soon as this returns: providers want a
 * fast 2xx, the real work happens in the worker.
 */
final readonly class PaymentInbox
{
    public function __construct(
        private Connection $connection,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return bool false when this event was already received (duplicate delivery)
     */
    public function receive(PaymentNotification $notification): bool
    {
        return $this->connection->transactional(function (Connection $connection) use ($notification): bool {
            $id = Uuid::v7();

            // ON CONFLICT: a duplicate is not an error, and unlike catching a
            // unique violation it leaves the transaction (and the ORM) usable.
            $inserted = $connection->executeStatement(
                'INSERT INTO payment_events (id, provider, external_id, order_id, payment_reference, amount_cents, currency, received_at)
                 VALUES (:id, :provider, :externalId, :orderId, :paymentReference, :amountCents, :currency, :receivedAt)
                 ON CONFLICT (provider, external_id) DO NOTHING',
                [
                    'id' => $id,
                    'provider' => $notification->provider,
                    'externalId' => $notification->eventId,
                    'orderId' => $notification->orderId,
                    'paymentReference' => $notification->paymentReference,
                    'amountCents' => $notification->amountCents,
                    'currency' => $notification->currency,
                    'receivedAt' => $this->clock->now(),
                ],
                [
                    'id' => UuidType::NAME,
                    'orderId' => UuidType::NAME,
                    'receivedAt' => Types::DATETIME_IMMUTABLE,
                ],
            );

            if (0 === $inserted) {
                return false;
            }

            $this->bus->dispatch(new ProcessPaymentEvent($id));

            return true;
        });
    }
}
