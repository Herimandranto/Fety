<?php

declare(strict_types=1);

namespace App\Tests\Unit\Money;

use App\Money\Currency;
use PHPUnit\Framework\TestCase;

final class CurrencyTest extends TestCase
{
    public function testAriaryIsSentToProvidersInWholeUnits(): void
    {
        self::assertSame(45000, Currency::toProvider(4500000, 'MGA'));
        self::assertSame(4500000, Currency::fromProvider(45000, 'mga'));
        self::assertSame(1250, Currency::toProvider(1250, 'EUR'));
        self::assertSame(999, Currency::fromProvider(999, 'usd'));
    }

    public function testAmountsAreFormattedLikeTheFront(): void
    {
        self::assertSame("45\u{202F}000\u{00A0}Ar", Currency::format(4500000, 'MGA'));
        self::assertSame("1\u{202F}234,50\u{00A0}€", Currency::format(123450, 'EUR'));
        self::assertSame("9,99\u{00A0}$", Currency::format(999, 'USD'));
    }
}
