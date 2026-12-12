<?php

namespace App\Domain\Jobs\Briefs;

/**
 * Strana zápisu poptávky (#1580): komu zápis patří. Bára při rozhovoru se zákazníkem ví obě strany, aby se neptala
 * dvakrát; zákazník ale smí vidět jen {@see self::Customer} (portál, shrnutí, karta pro zákazníka).
 * {@see self::Company} je zápis firmy, interní, a ven z firmy nejde.
 */
enum BriefSide: string
{
    /** Věcná část poptávky; smí ji vidět zákazník. */
    case Customer = 'customer';

    /** Zápis firmy; zákazník ho nevidí. */
    case Company = 'company';
}
