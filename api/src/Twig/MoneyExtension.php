<?php

declare(strict_types=1);

namespace App\Twig;

use App\Money\Currency;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/** {{ order.totalCents|money(order.currency) }} → "45 000 Ar", "12,50 €". */
final class MoneyExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [new TwigFilter('money', Currency::format(...))];
    }
}
