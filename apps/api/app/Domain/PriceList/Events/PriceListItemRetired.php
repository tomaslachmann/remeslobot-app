<?php

namespace App\Domain\PriceList\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;
use App\Domain\PriceList\PriceListItemState;

/**
 * Položka je z ceníku vyřazená (#525); `previous_state` je stav, ze kterého ji řemeslník vyřadil. Položka i její
 * historie zůstávají.
 */
final class PriceListItemRetired implements EventType
{
    public function name(): string
    {
        return 'price_list_item.retired';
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
        return ['previous_state' => Field::oneOf(PriceListItemState::Unconfirmed, PriceListItemState::Confirmed)];
    }
}
