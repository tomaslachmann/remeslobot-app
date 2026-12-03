<?php

namespace App\Domain\Assistant\Handoff\DoneWrites;

use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantTurn;
use App\Support\Registry\Named;

/**
 * Věta o zápisu, který nástroj v tahu provedl, pro kartu předání (#1726): co se už stalo, ať to řemeslník nezopakuje.
 * Každý nástroj, jehož zápis nemá v rozhovoru blok ani kartu s popisem, má jeden modul ve vlastní podsložce a jméno modulu je jméno
 * nástroje; jádro ({@see DoneWrites}) modul jen najde v {@see WriteSummaries} a podle nástroje se nevětví. Věta smí zopakovat oznámení
 * v rozhovoru (platba zapsaná rovnou ho má): chybějící věta je horší než zdvojená. Nástroj bez modulu (čtení, zprávy,
 * karty a zápisy s vlastní stopou v rozhovoru) se na kartě nevypisuje.
 *
 * Modul vidí výsledek příkazu a čte záznamy firmy tahu; větu skládá jen z uložených údajů, ne z toho, co řekl model.
 */
interface WriteSummary extends Named
{
    /**
     * Jedna věta pro řemeslníka o zápisu s výsledkem `$result`, nebo `null`, když se k němu věta složit nedá.
     */
    public function sentence(Result $result, AssistantTurn $turn): ?string;
}
