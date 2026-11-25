<?php

declare(strict_types=1);

namespace App\Checkout;

use ApiPlatform\Validator\Exception\ValidationException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * Business rule broken during checkout → 422 with a regular violation list,
 * so the front shows the message next to the right cart line.
 */
final class CheckoutViolation
{
    public static function at(string $propertyPath, string $message): ValidationException
    {
        return new ValidationException(new ConstraintViolationList([
            new ConstraintViolation($message, null, [], null, $propertyPath, null),
        ]));
    }
}
