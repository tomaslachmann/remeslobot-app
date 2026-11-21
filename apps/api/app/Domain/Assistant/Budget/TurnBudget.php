<?php

namespace App\Domain\Assistant\Budget;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Internal\TurnAnswer;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnLoop;
use App\Domain\Assistant\Modes\TurnMode;
use LogicException;

/**
 * Strop útraty tahu (#1273, varianta B z #1272, obdoba `maxBudgetUsd` v Agent SDK): kolik smí tah stát v mikro-USD,
 * než se model tahu zavolá znovu. Smyčka ({@see TurnLoop}) a vynucená odpověď ({@see TurnAnswer}) se ptají před
 * každým voláním modelu tahu; vyčerpaný strop ukončí tah zálohou {@see FallbackReason::TurnBudget}. Hlídá se před
 * voláním, takže tah smí strop přetáhnout o cenu posledního volání.
 *
 * Co strop vidí: součet volání modelu tahu (`assistant_turns.cost_microusd`, kroky `model_reply` i `model_failure`).
 * Co nevidí: volání stranou uvnitř tahu (kontrola tvrzení, koncept odpovědi zákazníkovi, odpověď v šuplíku, kontrola
 * diktátu, shoda místnosti, věta o změnách). Ta jdou pod svůj účel do útraty firmy a jejích stropů a běží i po
 * vyčerpání stropu tahu (nástroje odpovědi, která strop vyčerpala, i konec tahu podle režimu). Volání mimo ceník
 * (`ai.prices`) má v tahu cenu 0, ne odhad jako v útratě firmy: odhad je ve vnitřku modulu `Ai`.
 * TODO(#196): započítat do stropu tahu volání stranou a odhad volání mimo ceník.
 *
 * Strop patří k režimu podle jeho jména v konfiguraci (`assistant.turn_budget.modes`, jinak výchozí), bez větvení
 * podle druhu. Výši po režimech nenavrhujeme od stolu: vezme se z `cost_microusd` po zkoušce fáze 2.
 */
final readonly class TurnBudget
{
    public function __construct(private TurnJournal $journal) {}

    /** Strop útraty tahu režimu `$mode` v mikro-USD. */
    public function limit(TurnMode $mode): int
    {
        $limit = config('assistant.turn_budget.modes.'.$mode->name(), config('assistant.turn_budget.default_microusd'));

        return is_int($limit) && $limit > 0 ? $limit : throw new LogicException("Strop útraty tahu režimu {$mode->name()} musí být kladné celé číslo.");
    }

    /** Vyčerpal tah strop svého režimu? Na stropu přesně už ano: další volání by ho přetáhlo. */
    public function exhausted(AssistantTurn $turn, TurnMode $mode): bool
    {
        return $this->journal->spent($turn) >= $this->limit($mode);
    }
}
