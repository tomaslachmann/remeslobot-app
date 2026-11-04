<?php

namespace App\Domain\Assistant\Modes;

use App\Domain\Actions\Actor;
use App\Domain\Ai\Effort;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Rooms\InitiatedBy;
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
     * Za koho parťák v tahu jedná: s tím aktérem jdou nástroje přes `Actions::run` a podle něj
     * rozhoduje třída rizika. Rozhovor se zákazníkem `Actor::assistant` (strana zákazníka),
     * rozhovor s parťákem `Actor::assistantFor` uživatele rozhovoru (#219).
     */
    public function actor(AssistantTurn $turn): Actor;

    /**
     * Rozsah zákazníka, ve kterém brána o voláních tahu rozhoduje (#344): v rozhovoru se zákazníkem
     * zákazník místnosti ({@see TurnScope::customer()}), jinde ho určí nástroj
     * ({@see TurnScope::byTool()}). Nástroj, který tvrdí jiného zákazníka než režim, brána odmítne.
     */
    public function scope(AssistantTurn $turn): TurnScope;

    /**
     * Kolik volání nástrojů smí tah udělat (návrh §1.3), i uvnitř jedné odpovědi modelu: volání
     * nad strop brána odmítne. Po stropu se model už nevolá a tah skončí zálohou.
     */
    public function toolCallLimit(): int;

    /** Krátký blok instrukcí režimu (vrstva 3), stejný pro všechny firmy. */
    public function instructions(): string;

    public function thinking(): Thinking;

    /** `null` = výchozí úsilí z konfigurace. */
    public function effort(): ?Effort;

    /**
     * Smí model v jedné odpovědi volat víc nástrojů? V režimech zákazníka ne: požadavek jde
     * poskytovateli a každé další volání téže odpovědi brána odmítne.
     */
    public function parallelToolCalls(): bool;

    /**
     * Zdroje vstupů režimu: kanály místnosti (jména z registru kanálů), ze kterých tah bere
     * vstupy a jejichž příchozí zpráva spouští asynchronní tah v tomto režimu. Prázdné = režim
     * zprávy místnosti nespouštějí (hovor běží synchronně, #45).
     *
     * @return list<string>
     */
    public function sources(): array;

    /**
     * Nejvolnější původ odchozí zprávy, který smí nést návrh založený tahem v tomto režimu
     * (rozhovor se zákazníkem `reply`, diktát řemeslníka `tradesman`, jinak `assistant`).
     * Původ z obsahu návrhu ho nepřekročí (review #186, S3).
     */
    public function proposalOrigin(): InitiatedBy;

    /**
     * Konec tahu: model odpověděl bez volání nástrojů. Modul předá, co režim předává (invariant
     * odchozí zprávy, návrh §1.3), nebo vrátí důvod zálohy, když odpověď předat nemůže; zálohu
     * pak obslouží jádro. Po pádu se může zavolat znovu se stejným koncem, proto předává
     * idempotentně (klíče z `TurnKey`).
     */
    public function finish(TurnEnd $end): ?FallbackReason;

    /**
     * Dostane zákazník při záloze od režimu zprávu (šablonu předání)? Rozhodne se předem, aby
     * návrh předání řemeslníkovi říkal pravdu dřív, než zpráva odejde.
     */
    public function notifiesCustomer(AssistantTurn $turn, TurnInputs $inputs): bool;

    /**
     * Záloha: co režim předá mimo řemeslníka (zákazníkovi šablonu předání). Jádro ji volá jen
     * po {@see notifiesCustomer()} = `true` a po návrhu předání řemeslníkovi. Odmítnutí
     * odchozích zpráv je výsledek (zapíše se do logu), ne výjimka. Idempotentní jako {@see finish()}.
     */
    public function fallBack(AssistantTurn $turn, TurnInputs $inputs): void;
}
