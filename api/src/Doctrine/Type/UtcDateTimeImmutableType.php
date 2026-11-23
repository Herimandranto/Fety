<?php

declare(strict_types=1);

namespace App\Doctrine\Type;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\DateTimeImmutableType;

/**
 * Replaces Doctrine's "datetime_immutable" type: every date is converted to UTC
 * before being written, and read back as UTC.
 *
 * Without it, "2026-12-20T20:00:00+01:00" sent by a client would be stored as
 * "2026-12-20 20:00:00" (the offset is dropped by the column type) and read back
 * as 20:00 UTC — one hour off. Display time zones are the front-end's job
 * (each Event carries its own IANA time zone).
 *
 * @see config/packages/doctrine.yaml (dbal.types)
 */
final class UtcDateTimeImmutableType extends DateTimeImmutableType
{
    private static ?\DateTimeZone $utc = null;

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value instanceof \DateTimeImmutable) {
            $value = $value->setTimezone(self::utc());
        }

        return parent::convertToDatabaseValue($value, $platform);
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?\DateTimeImmutable
    {
        if (null === $value || $value instanceof \DateTimeImmutable) {
            return $value;
        }

        $date = \DateTimeImmutable::createFromFormat($platform->getDateTimeFormatString(), (string) $value, self::utc());
        if (false === $date) {
            return parent::convertToPHPValue($value, $platform);
        }

        return $date;
    }

    private static function utc(): \DateTimeZone
    {
        return self::$utc ??= new \DateTimeZone('UTC');
    }
}
