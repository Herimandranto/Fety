<?php

declare(strict_types=1);

namespace App\Factory;

use App\Entity\VenueSection;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * A venue block with its seats generated (rows × seats per row).
 *
 * @extends PersistentObjectFactory<VenueSection>
 */
final class VenueSectionFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return VenueSection::class;
    }

    #[\Override]
    protected function initialize(): static
    {
        return $this->afterInstantiate(static function (VenueSection $section): void {
            $section->generateSeats();
        });
    }

    protected function defaults(): array
    {
        return [
            'venue' => VenueFactory::new(),
            'name' => 'Parterre',
            'firstRow' => 'A',
            'rowCount' => 5,
            'seatsPerRow' => 10,
        ];
    }
}
