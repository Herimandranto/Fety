<?php

declare(strict_types=1);

namespace App\Factory;

use App\Entity\TicketType;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<TicketType>
 */
final class TicketTypeFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return TicketType::class;
    }

    protected function defaults(): array
    {
        return [
            'event' => EventFactory::new(),
            'name' => self::faker()->randomElement(['Standard', 'Early bird', 'VIP', 'Fosse', 'Balcon']),
            'priceCents' => self::faker()->numberBetween(10, 80) * 100,
            'quota' => self::faker()->numberBetween(50, 300),
            'maxPerOrder' => 10,
        ];
    }
}
