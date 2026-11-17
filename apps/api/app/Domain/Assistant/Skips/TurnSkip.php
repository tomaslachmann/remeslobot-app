<?php

namespace App\Domain\Assistant\Skips;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\TurnFallback;
use App\Support\Registry\Named;

/**
 * Tah bez modelu: pojistka, která před prvním voláním modelu rozhodne, že tah model nezavolá a skončí rovnou
 * zálohou s důvodem (denní strop tahů na zákazníka, #235). Co pak dostane zákazník a řemeslník, říká modul
 * důvodu zálohy ({@see TurnFallback}), stejně jako u každé jiné zálohy; jádro tahu se podle pojistky nevětví.
 * Modul v podsložce `Skips/<Pojistka>` registrovaný pod {@see AssistantServiceProvider::SKIPS}.
 */
interface TurnSkip extends Named
{
    /**
     * Důvod, proč tah `$turn` skončí bez modelu, nebo `null`, když model zavolat smí. Kterých režimů a podnětů
     * se pojistka týká, ví jen ona; tah, který se jí netýká, pustí. Pojistka z pořadí tahů vrací pro tentýž tah
     * pořád totéž, i po pádu workeru. Pojistka ze stavu firmy (úsporný režim) smí po pádu rozhodnout jinak, když
     * se stav mezitím změnil; druhou zprávu tahu zákazníkovi i tak blokuje klíč zálohy.
     */
    public function reason(AssistantTurn $turn): ?FallbackReason;
}
