<?php

namespace App\Domain\Rooms\Outbound\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/** Řemeslník změnil, kdy parťák smí zákazníkům sám psát; okno je v nastavení, ne v payloadu. */
final class OutboundSettingsChanged implements EventType
{
    public function name(): string
    {
        return 'outbound.settings_changed';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'outbound_settings';
    }

    public function payload(): array
    {
        return ['version' => Field::integer()];
    }
}
