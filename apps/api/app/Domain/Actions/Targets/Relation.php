<?php

namespace App\Domain\Actions\Targets;

/** Jak se úkon entity týká ({@see Target}). */
enum Relation: string
{
    /** Účinek jde jí: příjemce zprávy. */
    case Recipient = 'recipient';

    /** Úkon je o ní: záznam, zakázka, zákazník, za kterého příjemce jedná. */
    case Subject = 'subject';
}
