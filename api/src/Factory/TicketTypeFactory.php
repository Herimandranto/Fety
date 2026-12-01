<?php

declare(strict_types=1);

namespace App\Factory;

use App\Entity\Event;
use App\Entity\TicketType;
use App\Enum\TicketTypeKind;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<TicketType>
 */
final class TicketTypeFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return TicketType::class;
    }

    public function seated(): self
    {
        return $this->with(['kind' => TicketTypeKind::Seated, 'quota' => 0]);
    }

    /**
     * No category given: reuse (or create) the event organizer's category named
     * like the ticket type, so tests and fixtures can keep passing just a name.
     */
    #[\Override]
    protected function initialize(): static
    {
        // Before instantiation: creating the category flushes, and the new ticket
        // type must not exist yet (it would be cascaded from its event without category).
        return $this->beforeInstantiate(static function (array $attributes): array {
            if (isset($attributes['category'])) {
                return $attributes;
            }

            $event = $attributes['event'] ?? null;
            if ($event instanceof EventFactory) {
                $event = $attributes['event'] = $event->create();
            }
            $organizer = $event instanceof Event ? $event->getOrganizer() : null;
            if (null === $organizer) {
                return $attributes;
            }

            $name = (string) ($attributes['name'] ?? 'Standard');
            $attributes['category'] = TicketCategoryFactory::findOrCreate([
                'organizer' => $organizer,
                'name' => $name,
                'color' => TicketCategoryFactory::colorFor($name),
            ]);

            return $attributes;
        });
    }

    protected function defaults(): array
    {
        return [
            'event' => EventFactory::new(),
            'name' => self::faker()->randomElement(['Standard', 'Early bird', 'VIP', 'Fosse', 'Balcon']),
            'priceCents' => self::faker()->numberBetween(10, 80) * 100,
            'quota' => self::faker()->numberBetween(50, 300),
            'maxPerOrder' => 10,
        ];
    }
}
