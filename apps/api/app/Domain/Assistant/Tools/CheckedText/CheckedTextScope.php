<?php

namespace App\Domain\Assistant\Tools\CheckedText;

/**
 * Co o návrhu textu zákazníkovi ({@see CheckedText}) říká volající nástroj, ne jádro (#1281): místnost, kam text jde,
 * jestli text odejde hned a kanál scénáře. Druh kontroly, pokusy a slova nálezu dává kanál odchozího textu (#1737).
 * Rozhovor píše do místnosti subjektu tahu kanálem vstupu tahu, myšlení do místnosti zákazníka ze složky subjektu:
 * tah z podnětů vstup ze zpráv nemá, proto kanál dává samo. Podklady kontroly z volání navíc k podkladům tahu dává
 * nástroj, který je zná (zpráva z rozhovoru s řemeslníkem o jeho slova, #1997).
 */
final readonly class CheckedTextScope
{
    /**
     * @param  bool  $sends  text odejde hned a nesmí slibovat víc, než pustila brána; jinak jde na kartu
     * @param  string|null  $channel  kanál, pro který se čte scénář tvrzení; `null` = kanál vstupu tahu
     * @param  list<array{kind: string, content: array<string, mixed>}>  $facts  podklady kontroly z volání, ověřené kódem
     * @param  string|null  $contactPersonId  kontaktní osoba, které text v místnosti zákazníka patří (#137): kontrola pak vidí jen zprávy s ní
     */
    public function __construct(
        public string $roomId,
        public bool $sends,
        public ?string $channel = null,
        public array $facts = [],
        public ?string $contactPersonId = null,
    ) {}
}
