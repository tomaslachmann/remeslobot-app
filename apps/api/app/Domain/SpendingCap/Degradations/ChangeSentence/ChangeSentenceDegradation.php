<?php

namespace App\Domain\SpendingCap\Degradations\ChangeSentence;

use App\Domain\SpendingCap\Degradations\OffFromSoftCap;

/** Věta o změnách z tahu (#461): nad měkkým stropem se neskládá, řemeslník dostane větu z kódu. */
final class ChangeSentenceDegradation extends OffFromSoftCap
{
    public const string NAME = 'change_sentence';

    public function name(): string
    {
        return self::NAME;
    }
}
