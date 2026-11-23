<?php

declare(strict_types=1);

namespace App\Factory;

use App\Entity\Venue;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<Venue>
 */
final class VenueFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return Venue::class;
    }

    protected function defaults(): array
    {
        return [
            'name' => 'Salle '.self::faker()->lastName(),
            'address' => self::faker()->streetAddress(),
            'city' => self::faker()->city(),
            'country' => 'FR',
            'capacity' => self::faker()->numberBetween(200, 5000),
            'createdBy' => UserFactory::new()->organizer(),
        ];
    }
}
