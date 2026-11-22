<?php

namespace App\Domain\Assistant\Tools\CheckedText;

use App\Domain\Assistant\ClaimChecks\Kinds\CheckKind;

/**
 * Co o textu po kontrole ({@see CheckedText}) říká volající nástroj, ne jádro (#1281): místnost, kam text jde,
 * druh kontrolního volání, pokusy nástroje, jestli text odejde hned, jak nástroj svému textu říká a kanál scénáře.
 * Rozhovor píše do místnosti subjektu tahu kanálem vstupu tahu, myšlení do místnosti zákazníka ze složky subjektu:
 * tah z podnětů vstup ze zpráv nemá, proto kanál dává samo.
 */
final readonly class CheckedTextScope
{
    /**
     * @param  string  $checkKind  jméno druhu kontroly ({@see CheckKind})
     * @param  bool  $sends  text odejde hned a nesmí slibovat víc, než pustila brána; jinak jde na kartu
     * @param  string  $unsent  začátek výsledku pro model, když text neprošel, slovy nástroje (ženský rod: „Odpověď neodešla“)
     * @param  string|null  $channel  kanál, pro který se čte scénář tvrzení; `null` = kanál vstupu tahu
     */
    public function __construct(
        public string $roomId,
        public string $checkKind,
        public TextAttempts $attempts,
        public bool $sends,
        public string $unsent,
        public ?string $channel = null,
    ) {}
}
