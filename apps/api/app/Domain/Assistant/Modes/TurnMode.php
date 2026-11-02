<?php

namespace App\Domain\Assistant\Modes;

use App\Domain\Ai\Effort;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\TurnEnd;
use App\Support\Registry\Named;

/**
 * Modul režimu tahu ({@see AssistantMode}) v podsložce `Modes/<Režim>`, registrovaný pod
 * {@see AssistantServiceProvider::MODES}; jméno modulu je hodnota režimu. Jádro tahu se podle
 * režimu nevětví: strop volání, instrukce (vrstva 3 kontextu), nastavení modelu, kanály, ze
 * kterých režim tah spouští, a co s odpovědí na konci, říká modul.
 */
interface TurnMode extends Named
{
    public function mode(): AssistantMode;

    /**
     * Kolik volání nástrojů smí tah udělat (návrh §1.3). Po stropu se model už nevolá
     * a tah skončí otázkou řemeslníkovi.
     */
    public function toolCallLimit(): int;

    /** Krátký blok instrukcí režimu (vrstva 3), stejný pro všechny firmy. */
    public function instructions(): string;

    public function thinking(): Thinking;

    /** `null` = výchozí úsilí z konfigurace. */
    public function effort(): ?Effort;

    /** Smí model v jedné odpovědi volat víc nástrojů? V režimech zákazníka ne. */
    public function parallelToolCalls(): bool;

    /**
     * Zdroje vstupů režimu: kanály místnosti (jména z registru kanálů), ze kterých tah bere
     * vstupy a jejichž příchozí zpráva spouští asynchronní tah v tomto režimu. Prázdné = režim
     * zprávy místnosti nespouštějí (hovor běží synchronně, #45).
     *
     * @return list<string>
     */
    public function sources(): array;

    /** Otázka řemeslníkovi, kterou tah v tomto režimu předá, co sám nezvládne (záloha). */
    public function handoffQuestion(): string;

    /**
     * Konec tahu: model odpověděl bez volání nástrojů, nebo tah končí zálohou (strop volání,
     * neobnovitelný tah; odpověď je pak `null` a otázku řemeslníkovi už položilo jádro). Modul
     * předá, co režim předává (invariant odchozí zprávy, návrh §1.3). Po pádu se může zavolat
     * znovu se stejným koncem, proto předává idempotentně (klíče z `TurnKey`).
     */
    public function finish(TurnEnd $end): void;
}
