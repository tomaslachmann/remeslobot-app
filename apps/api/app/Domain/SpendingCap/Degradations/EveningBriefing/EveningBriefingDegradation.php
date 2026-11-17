<?php

namespace App\Domain\SpendingCap\Degradations\EveningBriefing;

use App\Domain\SpendingCap\Degradations\OffFromSoftCap;

/**
 * Večerní porada (ADR 0044, #196: nad měkkým stropem porada běží jen ráno). Nad stropem ji stráž
 * podnětů `EveningBriefingGuard` (Hlídač) sloučí do ranní porady, takže na ni model nevolá a nic z ní
 * se neztratí.
 */
final class EveningBriefingDegradation extends OffFromSoftCap
{
    public const string NAME = 'evening_briefing';

    public function name(): string
    {
        return self::NAME;
    }
}
