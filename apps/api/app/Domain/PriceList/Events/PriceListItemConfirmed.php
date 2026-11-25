<?php

namespace App\Domain\PriceList\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/**
 * Řemeslník položku potvrdil; `unit_price` je cena a `vat_code` sazba, se kterou ji potvrdil.
 */
final class PriceListItemConfirmed implements EventType
{
    public function name(): string
    {
        return 'price_list_item.confirmed';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'price_list_item';
    }

    public function payload(): array
    {
        return ['unit_price' => Field::integer(), 'vat_code' => Field::code()->nullable()];
    }
}
