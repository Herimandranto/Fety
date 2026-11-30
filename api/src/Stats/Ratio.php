<?php

declare(strict_types=1);

namespace App\Stats;

final class Ratio
{
    /** $part / $whole between 0 and 1, 4 decimals; 0 when there is nothing to divide. */
    public static function of(int $part, int $whole): float
    {
        return $whole > 0 ? round($part / $whole, 4) : 0.0;
    }
}
