<?php

declare(strict_types=1);

namespace App\Enum;

enum EventCategory: string
{
    case Concert = 'concert';
    case Festival = 'festival';
    case Theatre = 'theatre';
    case Sport = 'sport';
    case Conference = 'conference';
    case Workshop = 'workshop';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Concert => 'Concert',
            self::Festival => 'Festival',
            self::Theatre => 'Théâtre',
            self::Sport => 'Sport',
            self::Conference => 'Conférence',
            self::Workshop => 'Atelier',
            self::Other => 'Autre',
        };
    }
}
