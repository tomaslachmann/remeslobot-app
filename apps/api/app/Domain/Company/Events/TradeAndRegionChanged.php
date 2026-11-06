<?php

namespace App\Domain\Company\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/** Firmě se změnil obor nebo region. Hodnoty jsou jen ve firmě, v logu jen verze (ADR 0040). */
final class TradeAndRegionChanged implements EventType
{
    public function name(): string
    {
        return 'company.trade_and_region_changed';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'company';
    }

    public function payload(): array
    {
        return ['version' => Field::integer()];
    }
}
