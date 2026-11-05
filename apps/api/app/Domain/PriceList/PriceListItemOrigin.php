<?php

namespace App\Domain\PriceList;

/**
 * Odkud je aktuální cena položky: z diktátu, nebo ji řemeslník zadal ručně v aplikaci. Stejné
 * hodnoty hlídá CHECK `price_list_items_origin_check`.
 *
 * TODO(#63): přibude původ „z fotky faktury“ i s migrací CHECKu.
 */
enum PriceListItemOrigin: string
{
    case Dictation = 'dictation';
    case Manual = 'manual';
}
