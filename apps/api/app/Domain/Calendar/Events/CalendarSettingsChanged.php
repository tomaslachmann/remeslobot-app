<?php

namespace App\Domain\Calendar\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/** Nastavení kalendáře změněno; údaje jsou v nastavení, ne v payloadu události. */
final class CalendarSettingsChanged implements EventType
{
    public function name(): string
    {
        return 'calendar.settings_changed';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'calendar_settings';
    }

    public function payload(): array
    {
        return ['version' => Field::integer()];
    }
}
