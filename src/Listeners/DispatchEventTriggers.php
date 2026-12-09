<?php

namespace Packstub\Flow\Listeners;

use Illuminate\Support\Facades\Cache;
use Packstub\Flow\Facades\Flow;
use Packstub\Flow\Nodes\Triggers\EventFired;
use Throwable;

/**
 * Wildcard listener behind the "Event" trigger. The set of watched event
 * classes is read once per request (and cached), so the per-event cost is a
 * hash lookup.
 */
class DispatchEventTriggers
{
    public const CACHE_KEY = 'packstub-flow.event-triggers';

    /** @var array<string, true>|null */
    protected static ?array $watched = null;

    protected static bool $loading = false;

    /** Seconds a worker keeps its copy of the list before re-reading the cache. */
    public const REFRESH_AFTER = 60;

    protected static int $loadedAt = 0;

    /** @param array<int, mixed> $data */
    public function handle(string $eventName, array $data): void
    {
        if (! static::isWatched($eventName)) {
            return;
        }

        $event = $data[0] ?? null;

        if (! is_object($event)) {
            return;
        }

        Flow::dispatch(EventFired::class, ['event' => $event]);
    }

    public static function flush(): void
    {
        static::$watched = null;
        Cache::forget(self::CACHE_KEY);
    }

    protected static function isWatched(string $eventName): bool
    {
        $watched = static::watched();

        if ($watched === []) {
            return false;
        }

        if (isset($watched[$eventName])) {
            return true;
        }

        // A trigger configured with a parent class fires for subclasses too.
        foreach ($watched as $class => $_) {
            if (is_a($eventName, $class, true)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, true> */
    protected static function watched(): array
    {
        if (static::$watched !== null && time() - static::$loadedAt < self::REFRESH_AFTER) {
            return static::$watched;
        }

        // Loading the list runs queries, which fire Eloquent events that land
        // back here; ignore them until the list is ready.
        if (static::$loading) {
            return [];
        }

        static::$loading = true;

        try {
            $classes = Cache::get(self::CACHE_KEY);

            if (! is_array($classes)) {
                // A missing table is checked through the schema, never by a failing
                // query: on PostgreSQL that would abort the surrounding transaction
                // (a migration's), so every statement after it would fail. Only on a
                // cache miss, so a warm cache costs no schema query.
                if (! static::tableExists()) {
                    static::$loadedAt = time();

                    return static::$watched = [];
                }

                // Shared by every process: an app's scope on the trigger model must not shape it.
                $classes = Flow::triggerModel()::query()
                    ->withoutGlobalScopes()
                    ->where('type', EventFired::class)
                    ->get()
                    ->map(fn ($trigger): ?string => $trigger->config['event_class'] ?? null)
                    ->filter()
                    ->map(fn (string $class): string => ltrim($class, '\\'))
                    ->unique()
                    ->values()
                    ->all();

                Cache::put(self::CACHE_KEY, $classes, now()->addHour());
            }
        } catch (Throwable) {
            // Tables not migrated yet (fresh install, migrations running).
            return [];
        } finally {
            static::$loading = false;
        }

        static::$loadedAt = time();

        return static::$watched = array_fill_keys($classes, true);
    }

    protected static function tableExists(): bool
    {
        $trigger = new (Flow::triggerModel());

        return $trigger->getConnection()->getSchemaBuilder()->hasTable($trigger->getTable());
    }
}
