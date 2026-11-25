<?php

declare(strict_types=1);

namespace App\Checkout;

use App\Repository\OrderRepository;

/**
 * "FT-7K3D9QXA": 8 chars from an alphabet without look-alikes (0/O, 1/I/L),
 * easy to read over the phone. 31^8 ≈ 850 billion combinations; the unique
 * index on orders.reference stays the final guard.
 */
final readonly class OrderReferenceGenerator
{
    private const string ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    public function __construct(
        private OrderRepository $orders,
    ) {
    }

    public function generate(): string
    {
        do {
            $reference = 'FT-';
            for ($i = 0; $i < 8; ++$i) {
                $reference .= self::ALPHABET[random_int(0, \strlen(self::ALPHABET) - 1)];
            }
        } while ($this->orders->referenceExists($reference));

        return $reference;
    }
}
