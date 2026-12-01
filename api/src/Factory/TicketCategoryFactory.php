<?php

declare(strict_types=1);

namespace App\Factory;

use App\Entity\TicketCategory;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<TicketCategory>
 */
final class TicketCategoryFactory extends PersistentObjectFactory
{
    /** Default palette, one color per usual category name. */
    public const array COLORS = [
        'VVIP' => '#a855f7',
        'VIP' => '#f59e0b',
        'Or' => '#eab308',
        'Argent' => '#94a3b8',
        'Bronze' => '#c2410c',
        'Fan zone' => '#22c55e',
        'Standard' => '#3b82f6',
    ];

    public static function class(): string
    {
        return TicketCategory::class;
    }

    protected function defaults(): array
    {
        $name = self::faker()->unique()->randomElement(array_keys(self::COLORS)).' '.self::faker()->unique()->numberBetween(1, 99999);

        return [
            'organizer' => UserFactory::new()->organizer(),
            'name' => $name,
            'color' => self::faker()->hexColor(),
        ];
    }

    /** Color of a well-known name, else a stable color derived from the name. */
    public static function colorFor(string $name): string
    {
        return self::COLORS[$name] ?? '#'.substr(md5($name), 0, 6);
    }
}
