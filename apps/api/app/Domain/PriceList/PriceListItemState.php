<?php

namespace App\Domain\PriceList;

/**
 * Stav položky ceníku (CONTEXT: Ceník): parťák zákazníkovi říká a počítá jen potvrzené ceny. Vyřazená položka
 * (#525) v ceníku už neplatí, ale zůstává kvůli historii a dokladům, které na ni odkazují (ADR 0038: stav místo
 * mazání). Stejné hodnoty hlídá CHECK `price_list_items_state_check`.
 */
enum PriceListItemState: string
{
    case Unconfirmed = 'unconfirmed';
    case Confirmed = 'confirmed';
    case Retired = 'retired';
}
