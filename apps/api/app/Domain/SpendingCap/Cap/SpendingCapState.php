<?php

namespace App\Domain\SpendingCap\Cap;

use App\Domain\SpendingCap\Degradations\OffFromSoftCap;

enum SpendingCapState
{
    case Below;
    case Soft;
    case Hard;

    /** Šetří se: od měkkého stropu (i při neznámé útratě) nejedou funkce degradací ({@see OffFromSoftCap}); jediná definice. */
    public function saving(): bool
    {
        return $this !== self::Below;
    }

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
