<?php

declare(strict_types=1);

namespace App\Money;

/**
 * Currencies the platform can sell in. Amounts are always stored in hundredths
 * ("cents") of the unit, whatever the currency: 45 000 Ar is stored 4 500 000.
 *
 * Some currencies have no subunit in practice (ariary): payment providers
 * expect whole units, so their amounts must stay multiples of 100 and are
 * divided by 100 on the way to the provider.
 */
final class Currency
{
    /** ISO 4217 code => [label, symbol]. */
    public const array SUPPORTED = [
        'EUR' => ['Euro', '€'],
        'MGA' => ['Ariary malgache', 'Ar'],
        'USD' => ['Dollar américain', '$'],
    ];

    /** Stripe's zero-decimal currencies among the supported ones. */
    private const array ZERO_DECIMAL = ['MGA'];

    public const string DEFAULT = 'EUR';

    /** @return list<string> */
    public static function codes(): array
    {
        return array_keys(self::SUPPORTED);
    }

    public static function isZeroDecimal(string $currency): bool
    {
        return \in_array(strtoupper($currency), self::ZERO_DECIMAL, true);
    }

    /** Smallest amount step, in cents: 100 for the ariary (no subunit), 1 otherwise. */
    public static function step(string $currency): int
    {
        return self::isZeroDecimal($currency) ? 100 : 1;
    }

    /** Amount as the payment provider expects it (whole units for zero-decimal currencies). */
    public static function toProvider(int $cents, string $currency): int
    {
        return self::isZeroDecimal($currency) ? intdiv($cents, 100) : $cents;
    }

    public static function fromProvider(int $amount, string $currency): int
    {
        return self::isZeroDecimal($currency) ? $amount * 100 : $amount;
    }

    /** "45 000 Ar", "12,50 €", "9,99 $" — same rendering as the front. */
    public static function format(int $cents, string $currency): string
    {
        $currency = strtoupper($currency);
        $decimals = self::isZeroDecimal($currency) ? 0 : 2;
        $symbol = self::SUPPORTED[$currency][1] ?? $currency;

        return number_format($cents / 100, $decimals, ',', "\u{202F}")."\u{00A0}".$symbol;
    }
}
