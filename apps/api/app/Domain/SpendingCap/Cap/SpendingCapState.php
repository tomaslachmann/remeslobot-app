<?php

namespace App\Domain\SpendingCap\Cap;

use App\Domain\SpendingCap\Degradations\OffFromSoftCap;
use App\Domain\SpendingCap\ReducedMode\ReducedModeInEffect;

enum SpendingCapState
{
    case Below;
    case Soft;
    case Hard;

    /** Věci navíc jsou pozastavené: od měkkého stropu, i při neznámé útratě, nejedou degradace ({@see OffFromSoftCap}); jediná definice. Úsporný režim obsluhy zákazníka je jiný fakt ({@see ReducedModeInEffect}). */
    public function extrasPaused(): bool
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
