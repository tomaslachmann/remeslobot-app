<?php

namespace App\Domain\Steps\Undo;

use App\Domain\Actions\Action;
use App\Domain\Steps\AssistantStep;
use App\Domain\Steps\StepChange;
use App\Support\Registry\Named;

/**
 * Vrácení kroku „udělal“ z deníku (#1549) pro jednu změnu kroku ({@see StepChange}): jméno varianty je hodnota změny,
 * kterou vrací (`cost_recorded`…). Varianta jen řekne, jestli krok teď vrátit jde, a dá existující akci, která ho
 * vrátí; vlastní logiku vrácení nemá. Akce musí mít stejnou třídu rizika jako zápis, který vrací (vnitřní evidence
 * firmy, nic nejde ven). Nová vratná změna = nová varianta a registrace pod {@see StepUndos}, jádro se nemění.
 */
interface StepUndo extends Named
{
    /**
     * Proč kroky `$steps` (všechny této varianty) teď vrátit nejdou, jako věty pro řemeslníka (tyká, bez mechaniky);
     * `null` u kroku, který jde vrátit. Rozhoduje stav v databázi, ne paměť aplikace. Čte se pro celou stránku deníku
     * najednou, ne po jednom kroku.
     *
     * @param  list<AssistantStep>  $steps
     * @return array<string, string|null> podle ID kroku
     */
    public function refusals(array $steps): array;

    /**
     * Existující akce, která krok `$step` vrátí; `null`, když ji z kroku sestavit nejde (krok nenese, co akce
     * potřebuje). Neříká, že krok vrátit jde: to řekne {@see refusals()}.
     */
    public function action(AssistantStep $step): ?Action;
}
