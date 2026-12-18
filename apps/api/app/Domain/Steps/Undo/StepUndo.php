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
     * Proč krok `$step` teď vrátit nejde, jako věta pro řemeslníka (tyká, bez mechaniky), nebo `null`, když jde.
     * Rozhoduje stav v databázi, ne paměť aplikace.
     */
    public function refusal(AssistantStep $step): ?string;

    /** Existující akce, která krok `$step` vrátí; volá se jen, když {@see refusal()} vrátilo `null`. */
    public function action(AssistantStep $step): Action;
}
