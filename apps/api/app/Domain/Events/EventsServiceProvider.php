<?php

namespace App\Domain\Events;

use App\Domain\Events\Internal\Blocked\ListBlockedCommand;
use App\Domain\Events\Internal\Blocked\RetryBlockedCommand;
use App\Domain\Events\Internal\WorkCommand;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Modul událostí: registr typů, log a worker konzumentů (ADR 0035, 0038, 0040).
 */
final class EventsServiceProvider extends ServiceProvider
{
    /** Typy událostí ({@see EventType}) se registrují pod tímto tagem v modulu, kterému patří. */
    public const string TYPES = 'events.types';

    /** Konzumenti logu ({@see Consumer}) se registrují pod tímto tagem v modulu, kterému patří. */
    public const string CONSUMERS = 'events.consumers';

    /**
     * Pojistky za myšlení u podnětu, který stráž zahodila nebo sloučila do porady ({@see CoversSkippedCue}, review #1344
     * S1); registrují se pod tímto tagem v modulu, kterému patří, Hlídač je jen čte.
     */
    public const string SKIPPED_CUE_COVERS = 'events.skipped_cue_covers';

    public function register(): void
    {
        // Jednou za proces: vadný typ shodí první použití registru, ne každou akci.
        $this->app->singleton(EventTypes::class, function (Application $app): EventTypes {
            /** @var iterable<EventType> $types */
            $types = $app->tagged(self::TYPES);

            return new EventTypes($types);
        });

        $this->app->bind(EventConsumers::class, function (Application $app): EventConsumers {
            /** @var iterable<Consumer> $consumers */
            $consumers = $app->tagged(self::CONSUMERS);

            return new EventConsumers($consumers, $app->make(EventLog::class));
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([WorkCommand::class, ListBlockedCommand::class, RetryBlockedCommand::class]);
        }
    }
}
