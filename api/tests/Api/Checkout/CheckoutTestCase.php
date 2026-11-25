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
