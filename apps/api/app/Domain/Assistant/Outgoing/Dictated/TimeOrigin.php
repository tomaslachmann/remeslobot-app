<?php

namespace App\Domain\Assistant\Outgoing\Dictated;

/**
 * Odkud je čas, který do zprávy na pokyn řemeslníka doplnil kód (#2064, #1597): hodnota jde kontrole jako data
 * ({@see FilledTime::evidence()}) a co znamená, říká odstavec kontroly `CheckFactsGuide::TIMES`. Kód se podle ní nevětví.
 */
enum TimeOrigin: string
{
    /** Termín, který už je v kalendáři firmy (zrušení): fakt systému, kontrola ho neověřuje. */
    case Calendar = 'calendar';

    /** Čas, který parťák vybral z jeho slov (nabídka, nový čas přesunu): musí plynout z toho, co řekl. */
    case HisWords = 'his_words';
}
