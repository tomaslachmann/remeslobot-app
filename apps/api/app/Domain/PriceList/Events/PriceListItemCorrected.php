<?php

namespace App\Domain\PriceList\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;
use App\Domain\Units\Unit;

/**
 * Nepotvrzená položka je opravená (#525): nové a předchozí hodnoty. Název je volný text, v payloadu je jen to, jestli
 * se změnil (ADR 0040).
 */
final class PriceListItemCorrected implements EventType
{
    public function name(): string
    {
        return 'price_list_item.corrected';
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
            'renamed' => Field::boolean(),
            'unit' => Field::oneOf(...Unit::cases()),
            'previous_unit' => Field::oneOf(...Unit::cases()),
            'unit_price' => Field::integer(),
            'previous_unit_price' => Field::integer(),
            'vat_code' => Field::code()->nullable(),
            'previous_vat_code' => Field::code()->nullable(),
        ];
    }
}
