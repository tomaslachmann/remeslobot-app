<?php

namespace Tests\Support\Events;

use App\Domain\Events\EventsServiceProvider;

/**
 * Zaregistruje testovací typ události a konzumenta v aplikaci testu a vynuluje jejich stav.
 */
final class TestEvents
{
    public static function register(): void
    {
        RecordingConsumer::reset();
        RecordTestEvent::$during = null;
        app()->tag([TestEvent::class], EventsServiceProvider::TYPES);
        app()->tag([RecordingConsumer::class], EventsServiceProvider::CONSUMERS);
    }
}
