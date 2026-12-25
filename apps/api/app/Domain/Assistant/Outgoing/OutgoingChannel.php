<?php

namespace App\Domain\Assistant\Outgoing;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\Kinds\CheckKind;
use App\Domain\Assistant\Internal\RestoredTurn;
use App\Support\Registry\Named;

/**
 * Kanál odchozího textu (#1737): cesta, kterou text od Báry odchází člověku (odpověď zákazníkovi, zpráva Hlídače…).
 * Každý kanál je modul ve vlastní podsložce, registrovaný v {@see OutgoingChannels}; drží jen své nastavení: druh
 * kontroly, podklady, stropy, slova a zálohu. Jádro ({@see OutgoingText}) se podle kanálu nevětví.
 */
interface OutgoingChannel extends Named
{
    /** Jméno druhu kontroly tvrzení ({@see CheckKind}). */
    public function checkKind(): string;

    /** Stropy pokusů a co se stane, když dojdou. */
    public function limits(): Limits;

    /** Jak se pokusy počítají. */
    public function tally(): Tally;

    /** Jak kanál svému textu říká, když neodešel, ženským rodem („Odpověď neodešla“); začíná tím nález stropu brány. */
    public function unsent(): string;

    /**
     * Výsledek nálezu kontroly: návod pro další pokus a důvod za větou o vyčerpaných pokusech. `$listed` jsou nálezy
     * kontroly spojené „; “. Zákaznické kanály mají sdílený tvar s novým čtením ({@see OutgoingText::reread()}).
     */
    public function finding(string $listed): Malformed;

    /** Co Bára dostane za volání, které obnovený tah přehrává (výsledek už má a neodešlo). */
    public function replayed(): string;

    /** Běží nad návrhem kontrola tvrzení? Bez ní návrh projde rovnou. */
    public function checks(RestoredTurn $restored, Draft $draft): bool;

    /**
     * Data pro kontrolu ve tvaru, o kterém mluví instrukce druhu kontroly.
     *
     * @return array<string, mixed>
     */
    public function evidence(RestoredTurn $restored, Draft $draft): array;

    /**
     * Text, který kanál nabízí místo návrhu, když pokusy došly na nálezu; `null` = jen výsledek, že došly. Co se s ním
     * stane, určuje volající, ne šev: u věty řemeslníkovi odejde místo návrhu, u zprávy z rozhovoru s řemeslníkem (#2311)
     * a u odpovědi, která zákazníkovi předává slova řemeslníka (#2380), je to totéž znění, které samo odejít nesmí a jde
     * jen ke schválení.
     */
    public function fallback(AssistantTurn $turn, Draft $draft): ?string;
}
