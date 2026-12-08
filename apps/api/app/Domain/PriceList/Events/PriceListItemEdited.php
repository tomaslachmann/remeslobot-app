<?php

namespace App\Domain\PriceList\Events;

use App\Domain\Events\EventType;

/**
 * Potvrzená položka je upravená s podpisem (#525): název, jednotka nebo sazba, se změnou jednotky i cena. Pole jsou
 * stejná jako u opravy nepotvrzené ({@see PriceListItemCorrected}); název v payloadu není (ADR 0040).
 */
final class PriceListItemEdited implements EventType
{
    public function name(): string
    {
        return 'price_list_item.edited';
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
        return (new PriceListItemCorrected)->payload();
    }
}
