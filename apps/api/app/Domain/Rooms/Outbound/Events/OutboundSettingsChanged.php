<?php

namespace App\Domain\Rooms\Outbound\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/** Řemeslník změnil nastavení odchozích zpráv (privilegia); hodnota je v nastavení, ne v payloadu. Okno zpráv je dohoda (`rule.agreed`, #260). */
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
