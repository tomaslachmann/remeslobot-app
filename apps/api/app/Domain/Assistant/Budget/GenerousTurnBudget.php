<?php

namespace App\Domain\Assistant\Budget;

use App\Domain\Assistant\Modes\TurnMode;

/**
 * Pro režim, jehož rozpočet tahu ještě nikdo nezměřil ({@see TurnMode::turnBudget()}): štědrá výchozí hodnota
 * do zkoušky fáze 2 (#1273). Režim s vlastní výší z `cost_microusd` trait opustí a vrátí svůj rozpočet.
 */
trait GenerousTurnBudget
{
    public function turnBudget(): TurnBudget
    {
        return TurnBudget::generous();
    }
}
