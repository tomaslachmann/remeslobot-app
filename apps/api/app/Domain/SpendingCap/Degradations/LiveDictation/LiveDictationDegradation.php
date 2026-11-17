<?php

namespace App\Domain\SpendingCap\Degradations\LiveDictation;

use App\Domain\SpendingCap\Degradations\OffFromSoftCap;

/**
 * Živost diktátu (ADR 0042, Degradace): nad měkkým stropem model okna nezpracuje a blok dokončí
 * jen finální průchod po domluvení.
 */
final class LiveDictationDegradation extends OffFromSoftCap
{
    public const string NAME = 'live_dictation';

    public function name(): string
    {
        return self::NAME;
    }
}
