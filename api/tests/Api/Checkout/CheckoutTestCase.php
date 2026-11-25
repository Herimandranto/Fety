<?php

declare(strict_types=1);

namespace App\Tests\Api\Checkout;

use App\Entity\Event;
use App\Entity\TicketType;
use App\Entity\User;
use App\Factory\EventFactory;
use App\Factory\TicketTypeFactory;
use App\Tests\Api\ApiTestCase;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

abstract class CheckoutTestCase extends ApiTestCase
{
    /**
     * A ticket type on sale: published event in 10 days.
     *
     * @param array<string, mixed> $attributes
     */
    protected static function onSale(array $attributes = []): TicketType
    {
        return TicketTypeFactory::createOne($attributes + [
            'event' => EventFactory::new()->published()->startingIn(10),
            'priceCents' => 2500,
            'quota' => 10,
        ]);
    }

    /**
     * @param array<int, array{TicketType, int}> $lines
     *
     * @return array{items: list<array{ticketType: string, quantity: int}>, promoCode?: string}
     */
    protected static function cart(array $lines, ?string $promoCode = null): array
    {
        $body = ['items' => array_values(array_map(
            static fn (array $line): array => ['ticketType' => '/api/ticket_types/'.$line[0]->getId(), 'quantity' => $line[1]],
            $lines,
        ))];

        return null === $promoCode ? $body : $body + ['promoCode' => $promoCode];
    }

    /**
     * Plays the worker: handles every message waiting in the in-memory
     * "async" transport, including those dispatched by the handlers themselves.
     *
     * Call it right after the request that queued the messages: the kernel
     * reboots on the next request and the in-memory transport is emptied.
     *
     * @return list<class-string> classes of the handled messages, in order
     */
    protected static function runWorker(): array
    {
        $container = static::getContainer();
        $transport = $container->get('messenger.transport.async');
        \assert($transport instanceof InMemoryTransport);
        $bus = $container->get(MessageBusInterface::class);

        $handled = [];
        while ([] !== $envelopes = [...$transport->get()]) {
            foreach ($envelopes as $envelope) {
                $bus->dispatch($envelope->with(new ReceivedStamp('async')));
                $transport->ack($envelope);
                $handled[] = $envelope->getMessage()::class;
            }
        }

        return $handled;
    }

    /** Read straight from the database: the kernel (and its entity manager) reboots between requests. */
    protected static function sold(TicketType $ticketType): int
    {
        return (int) static::getContainer()->get(Connection::class)
            ->fetchOne('SELECT sold FROM ticket_types WHERE id = ?', [$ticketType->getId()->toRfc4122()]);
    }

    /**
     * @param list<mixed> $params
     */
    protected static function dbValue(string $sql, array $params = []): mixed
    {
        return static::getContainer()->get(Connection::class)->fetchOne($sql, $params);
    }

    protected static function eventOf(TicketType $ticketType): Event
    {
        return $ticketType->getEvent() ?? throw new \LogicException('Ticket type without event.');
    }

    protected static function organizerOf(TicketType $ticketType): User
    {
        return self::eventOf($ticketType)->getOrganizer() ?? throw new \LogicException('Event without organizer.');
    }
}
