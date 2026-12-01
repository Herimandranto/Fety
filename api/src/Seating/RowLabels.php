<?php

declare(strict_types=1);

namespace App\Seating;

/**
 * Row labels as on real seat plans: A, B, … Z, AA, AB, … (spreadsheet style).
 */
final class RowLabels
{
    /**
     * @return list<string> $count labels starting at $first
     */
    public static function sequence(string $first, int $count): array
    {
        $index = self::toIndex($first);
        $labels = [];
        for ($i = 0; $i < $count; ++$i) {
            $labels[] = self::fromIndex($index + $i);
        }

        return $labels;
    }

    /** "A" → 1, "Z" → 26, "AA" → 27. */
    public static function toIndex(string $label): int
    {
        $index = 0;
        foreach (str_split(strtoupper($label)) as $letter) {
            $index = $index * 26 + (\ord($letter) - 64);
        }

        return $index;
    }

    /** 1 → "A", 27 → "AA". */
    public static function fromIndex(int $index): string
    {
        $label = '';
        while ($index > 0) {
            $remainder = ($index - 1) % 26;
            $label = \chr(65 + $remainder).$label;
            $index = intdiv($index - 1, 26);
        }

        return $label;
    }
}
