<?php

namespace App\Domain\PriceList;

/**
 * Odkud je aktuální cena položky: z fotky faktury nebo nabídky, z diktátu, z rozhovoru s Bárou, nebo ji řemeslník zadal ručně
 * v aplikaci. Stejné hodnoty hlídá CHECK `price_list_items_origin_check`.
 */
enum PriceListItemOrigin: string
{
    case Dictation = 'dictation';
    case Conversation = 'conversation';
    case Photo = 'photo';
    case Manual = 'manual';
}
