<?php

namespace App\Domain\PriceList\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;
use App\Domain\PriceList\PriceListItemOrigin;

/**
 * Položka má novou cenu s původem. Stará cena a její původ zůstávají tady v logu (#25).
 */
final class PriceListItemPriceChanged implements EventType
{
    public function name(): string
    {
        return 'price_list_item.price_changed';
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
            'unit_price' => Field::integer(),
            'previous_unit_price' => Field::integer(),
            'origin' => Field::oneOf(...PriceListItemOrigin::cases()),
            'previous_origin' => Field::oneOf(...PriceListItemOrigin::cases()),
        ];
    }
}
