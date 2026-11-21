<?php

namespace App\Domain\Assistant\Context\Dossier;

use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;

/**
 * Jedno rozhodnutí myslícího tahu, jak ho vidí Bára ve složce: kdy, druh, důvod, případná poznámka a kdy se chtěla
 * podívat znovu, časy v pásmu firmy. Jediné místo pro složku subjektu i pro porady nad firmou.
 *
 * @phpstan-import-type Decision from DossierDecisions
 */
final class DecisionLine
{
    /**
     * @param  Decision  $decision
     * @return array<string, string>
     */
    public static function of(array $decision, Timezone $timezone): array
    {
        return [
            'at' => IsoTimeRange::instantIn($decision['decided_at'], $timezone),
            'kind' => $decision['kind'],
            'reason' => $decision['reason'],
            ...($decision['note'] === null ? [] : ['note' => $decision['note']]),
            ...($decision['look_again_at'] === null ? [] : ['look_again_at' => IsoTimeRange::instantIn($decision['look_again_at'], $timezone)]),
        ];
    }
}
