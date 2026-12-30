<?php

namespace App\Domain\Rooms\Outbound\Acts;

use App\Domain\Rules\Authorization\Consent;

/** Čím je zakázka zprávy jistá; bez hodnoty ji jen navrhla Bára a dohody na ní zprávu smí zpřísnit, ne pustit (#2537). */
enum JobKnownBy: string
{
    /** Pole odpovědi na kartě. */
    public const string FIELD = 'job_confirmed';

    /** Řekl ji záznam (termín, dokument, karta, na kterou řemeslník odpověděl). */
    case Record = 'record';

    /** Jmenuje ji karta: jistá je, až ji schválí člen, ne dohoda za něj. */
    case Card = 'card';

    public function certain(?Consent $consent): bool
    {
        return $this === self::Record || ($consent !== null && $consent !== Consent::Agreement);
    }
}
