<?php

declare(strict_types=1);

namespace App\Factory;

use App\Entity\Event;
use App\Enum\EventCategory;
use App\Enum\EventStatus;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<Event>
 */
final class EventFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return Event::class;
    }

    public function published(): self
    {
        return $this->with(['status' => EventStatus::Published]);
    }

    public function cancelled(string $reason = 'Annulé par l\'organisateur'): self
    {
        return $this->with(['status' => EventStatus::Cancelled, 'cancellationReason' => $reason]);
    }

    /** Starts in $days days (negative = in the past), lasts $hours hours. */
    public function startingIn(int $days, int $hours = 4): self
    {
        $startsAt = new \DateTimeImmutable(\sprintf('%+d days 20:00', $days));

        return $this->with([
            'startsAt' => $startsAt,
            'endsAt' => $startsAt->modify(\sprintf('+%d hours', $hours)),
        ]);
    }

    protected function defaults(): callable
    {
        return static function (): array {
            $startsAt = \DateTimeImmutable::createFromMutable(self::faker()->dateTimeBetween('+1 week', '+6 months'))->setTime(20, 0);

            return [
                'title' => rtrim(self::faker()->sentence(3), '.'),
                'description' => self::faker()->paragraphs(3, true),
                'category' => self::faker()->randomElement(EventCategory::cases()),
                'startsAt' => $startsAt,
                'endsAt' => $startsAt->modify('+4 hours'),
                'venue' => VenueFactory::new(),
                'organizer' => UserFactory::new()->organizer(),
                'status' => EventStatus::Draft,
            ];
        };
    }
}
