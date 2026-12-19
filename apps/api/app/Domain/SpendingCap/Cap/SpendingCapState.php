<?php

namespace App\Domain\SpendingCap\Cap;

enum SpendingCapState
{
    case Below;
    case Soft;
    case Hard;

    /** Stav stropu útraty jako klíč pro API a pro model (jediný převod). */
    /** @return 'below'|'soft'|'hard' */
    public function key(): string
    {
        return match ($this) {
            self::Below => 'below',
            self::Soft => 'soft',
            self::Hard => 'hard',
        };
    }
}
