<?php

namespace App\Domain\Assistant\Tools;

/**
 * Druh neúspěšného volání nástroje, jehož pokusy hlídá šev odchozího textu (`OutgoingText`, #1716, #1733). Každý druh má vlastní
 * strop a do cizího se nepočítá (zakladatel 1. 12. 2026: „Ano, zvlášť (Doporučeno)“): do stropu nálezů jdou jen nálezy
 * kontroly tvrzení, formální neúspěchy (chyba kontraktu, tvrzení bez opory, rada k tvrzení) mají svůj malý strop.
 * Druh říká místo, kde neúspěch vzniká, ne jméno nástroje. Krok výsledku ho nese ve sloupci `failure`. Formální neúspěch
 * se označí výslovně tam, kde vzniká; chyba bez druhu (jiné chyby nástroje, kroky před #1716) je nález jako před #1716:
 * zapomenutá značka nikdy nepřidá pokus navíc. Odmítnutí cesty ještě před kontrolou (pojistka, dohoda, příjemce, výzva
 * k představení; #2051) má vlastní druh, který se do pokusů nepočítá vůbec.
 */
enum AttemptFailure: string
{
    /** Nález kontroly tvrzení, i strop verdiktu z brány: text slibuje, co nemá oporu. */
    case Finding = 'finding';

    /** Volání nešlo ani ke kontrole: model ho špatně vyplnil, nebo dostal radu, co říct místo toho. */
    case Formal = 'formal';

    /**
     * Volání ke kontrole nešlo, protože ho odmítla cesta nástroje (pojistka, dohoda, příjemce, výzva k představení): text
     * modelu za to nemůže, takže pokus nespotřebuje (#2051: v tahu řemeslníka by jinak odmítnutí u jednoho zákazníka vzalo
     * pokusy všem). Označí ho cesta tam, kde odmítnutí vzniká (`WriteCustomerTool` a nástroje termínů se zprávou); bez značky je
     * chyba nález.
     */
    case Refusal = 'refusal';

    /** Druh uloženého kroku; bez druhu nález. */
    public static function of(?string $stored): self
    {
        return self::tryFrom($stored ?? '') ?? self::Finding;
    }
}
