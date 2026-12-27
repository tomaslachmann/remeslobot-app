<?php

namespace App\Domain\Rules\Authorization;

/** Jak se o úkonu dozví řemeslník ({@see Decision}, ADR 0051). Pořadí případů je od nejtiššího po nejhlasitější. */
enum Inform: int
{
    /** Jen deník, žádné oznámení. */
    case Log = 0;

    /** Vidět v aplikaci, bez push a bez věty v rozhovoru. */
    case Quiet = 1;

    /** Oznámení a push: tak je to i bez dohody. */
    case Alert = 2;

    /** Když o informování mluví víc dohod, platí hlasitější. */
    public function louderThan(self $other): bool
    {
        return $this->value > $other->value;
    }
}
