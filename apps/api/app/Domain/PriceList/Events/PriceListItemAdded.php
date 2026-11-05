<?php

namespace App\Domain\PriceList\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\Units\Unit;

/**
 * Do ceníku přibyla nepotvrzená položka. Název je volný text, v payloadu není (ADR 0040).
 */
final class PriceListItemAdded implements EventType
{
    public function name(): string
    {
        return 'price_list_item.added';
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
        return [
            'unit' => Field::oneOf(...Unit::cases()),
            'unit_price' => Field::integer(),
            'price_basis' => Field::code(),
            'vat_code' => Field::code()->nullable(),
            'origin' => Field::oneOf(...PriceListItemOrigin::cases()),
        ];
    }
}
