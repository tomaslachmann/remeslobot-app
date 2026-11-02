<?php

namespace Tests\Support\Events;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\Events\EventTypes;

/**
 * Zaregistruje testovací typy událostí a konzumenta v aplikaci testu a vynuluje jejich stav.
 */
final class TestEvents
{
    public static function register(): void
    {
        RecordingConsumer::reset();
        RecordTestEvent::$during = null;
        LinkedTestEvent::$column = 'job_id';
        app()->tag([TestEvent::class, LinkedTestEvent::class], EventsServiceProvider::TYPES);
        // Registr je singleton: po přidání typu ho sestav znovu.
        app()->forgetInstance(EventTypes::class);
        app()->tag([RecordingConsumer::class], EventsServiceProvider::CONSUMERS);
    }
}
