<?php

namespace App\Domain\PriceList;

/**
 * Stav položky ceníku (CONTEXT: Ceník): parťák zákazníkovi říká a počítá jen potvrzené ceny.
 * Stejné hodnoty hlídá CHECK `price_list_items_state_check`.
 */
enum PriceListItemState: string
{
    case Unconfirmed = 'unconfirmed';
    case Confirmed = 'confirmed';
}
