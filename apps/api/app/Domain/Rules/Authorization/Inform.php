<?php

namespace App\Domain\Rules\Authorization;

/**
 * Jak se o úkonu dozví řemeslník ({@see Decision}, ADR 0051). Hodnoty jsou hodnoty dohody o komunikaci (`notify`);
 * případy jsou seřazené od nejtiššího po nejhlasitější.
 */
enum Inform: string
{
    /** Jen deník, žádné oznámení. */
    case Log = 'log';

    /** Vidět v aplikaci, bez push a bez věty v rozhovoru. */
    case Quiet = 'quiet';

    /** Oznámení a push: tak je to i bez dohody. */
    case Alert = 'alert';

    /** Když o informování mluví víc dohod, platí hlasitější. */
    public function louderThan(self $other): bool
    {
        return array_search($this, self::cases(), true) > array_search($other, self::cases(), true);
    }
}
