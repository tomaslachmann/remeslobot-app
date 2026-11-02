<?php

namespace App\Domain\Rooms;

/**
 * Za koho zpráva mluví (CONTEXT: Zpráva): zákazník (i kontaktní osoba nebo kdokoli, kdo
 * píše zvenku), parťák, nebo řemeslník osobně. Kdo přesně psal, nese `author_person_id`.
 * Stejné hodnoty hlídá CHECK `room_messages_author_kind_check`.
 */
enum AuthorKind: string
{
    case Customer = 'customer';
    case Assistant = 'assistant';
    case Tradesman = 'tradesman';
}
