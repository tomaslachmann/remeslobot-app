<?php

namespace App\Domain\Assistant\Subjects;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\AssistantTurns;

/**
 * Subjekt tahu, který před prvním voláním modelu v tahu potřebuje něco dočíst (#1758 část B: místnost dodatečně přečte
 * karanténou zprávy, které úsporný režim nechal nepřečtené). {@see AssistantTurns} to zavolá jen u tahu, který opravdu
 * pustí model (pojistka ho nezastavila), mimo transakci; podle druhu subjektu se nevětví.
 */
interface PreparesModelTurn
{
    /** Volá se při každém pokusu tahu před smyčkou modelu, proto musí být idempotentní. */
    public function beforeModel(AssistantTurn $turn): void;
}
