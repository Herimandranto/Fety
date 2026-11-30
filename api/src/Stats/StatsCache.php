<?php

declare(strict_types=1);

namespace App\Stats;

use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * Naming of the stats cache keys and tags, in one place.
 *
 * One tag per event and one per organizer: a new order on event E clears
 * E's dashboard and its organizer's overview, nothing else.
 */
final readonly class StatsCache
{
    public function __construct(
        #[Target('stats.cache')]
        private TagAwareCacheInterface $cache,
    ) {
    }

    public static function eventTag(string $eventId): string
    {
        return 'event-'.$eventId;
    }

    public static function organizerTag(string $organizerId): string
    {
        return 'organizer-'.$organizerId;
    }

    /**
     * @template T
     *
     * @param list<string>  $tags
     * @param callable(): T $compute
     *
     * @return T
     */
    public function get(string $key, array $tags, callable $compute): mixed
    {
        return $this->cache->get($key, static function (ItemInterface $item) use ($tags, $compute): mixed {
            $item->tag($tags);

            return $compute();
        });
    }

    /**
     * @param list<string> $tags
     */
    public function invalidate(array $tags): void
    {
        $this->cache->invalidateTags($tags);
    }
}
