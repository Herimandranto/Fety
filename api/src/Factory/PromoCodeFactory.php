<?php

declare(strict_types=1);

namespace App\Factory;

use App\Entity\PromoCode;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<PromoCode>
 */
final class PromoCodeFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return PromoCode::class;
    }

    protected function defaults(): array
    {
        return [
            'event' => EventFactory::new(),
            'code' => strtoupper(self::faker()->unique()->bothify('PROMO-####')),
            'percentOff' => self::faker()->randomElement([10, 15, 20, 50]),
            'active' => true,
        ];
    }
}
