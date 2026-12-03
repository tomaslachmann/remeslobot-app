<?php

namespace App\Domain\Assistant;

use App\Domain\Assistant\Modes\TurnMode;

/**
 * Režim tahu (CONTEXT: Režim): v jakém kanálu a za koho tah běží (ADR 0041, návrh §1.5). Hodnota
 * je v `assistant_turns.mode` a hlídá ji CHECK. Co režim znamená (rada k počtu volání, instrukce,
 * nastavení modelu, co s odpovědí), říká jeho modul ({@see TurnMode}); jádro tahu se podle
 * režimu nevětví.
 */
enum AssistantMode: string
{
    /** Rozhovor s řemeslníkem v aplikaci. */
    case Tradesman = 'tradesman';

    /** Zákazník: výloha, mail, SMS, sdílená zpráva. */
    case Customer = 'customer';

    /** Hovor (služba `voice`, ADR 0036). */
    case Phone = 'phone';

    /** Hlídač: myslící tah, na pozadí porada a noční konsolidace (ADR 0044). */
    case Watcher = 'watcher';

    /** Živá krystalizace diktátu. */
    case Dictation = 'dictation';

    /** Hledání z lišty v Šuplíku: Bára odpoví tam, ne v rozhovoru (#896). */
    case DrawerSearch = 'drawer_search';

    /** Předpona proměnných prostředí režimu: vlastní model tahu je `AI_CUSTOMER_MODEL` (`config/ai.php`, `ai.modes`). */
    public function envPrefix(): string
    {
        return 'AI_'.strtoupper($this->value);
    }
}
