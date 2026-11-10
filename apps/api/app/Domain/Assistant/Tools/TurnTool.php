<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\TurnMode;
use App\Support\Registry\Named;

/**
 * Nástroj parťáka (CONTEXT: Nástroj): čtecí dotaz, nebo doménová akce přes `Actions::run`
 * s aktérem parťáka (ADR 0041). Modul v podsložce `Tools/<Nástroj>` registrovaný pod
 * {@see AssistantServiceProvider::TOOLS}; katalog v1 přinese #104. Jádro tahu se podle nástroje
 * nevětví a nerozlišuje čtecí a zápisové: obnovu po pádu řeší nástroj sám (viz {@see run()}).
 *
 * Katalog je singleton sestavený už při startu aplikace a žije celý běh workeru: nástroj v
 * konstruktoru nedostane scoped službu (svátky, kontext logu …), resolvuje ji až v {@see run()}
 * (review #379 S7, hlídá `TurnToolsGraphTest`).
 *
 * Jméno nástroje čte Bára a podle něj se rozhoduje, co udělá: sloveso napřed a stejné sloveso vždy
 * znamená totéž. `get_`, `list_` a `search_` jen čtou, ostatní slovesa jednají (#800; `search_`
 * je třetí čtecí sloveso, #843): `get_` přečte jednu věc, `list_` vypíše podle filtrů, `search_`
 * hledá podle slova. Podstatné jméno bez slovesa nebo sloveso, které jednou čte a jindy jedná,
 * Báru plete.
 */
interface TurnTool extends Named
{
    /** Definice pro model (vrstva 1 kontextu); jméno definice je jméno modulu. */
    public function definition(): Tool;

    /**
     * Typ, jehož statická třída rizika platí pro nástroj (ADR 0041: třída se nepíše ručně,
     * odvozuje se z typu akce): zápisový nástroj vrací typ akce, kterou provede, čtecí nástroj
     * sebe se značkou `Free`. Brána ji čte odtud, nikdy z argumentů modelu. S akcí, kterou
     * {@see run()} doopravdy provede, ho spojuje strop verdiktu z brány (#344): `Actions::run`
     * rozhodne třídu rizika pro skutečný typ akce a přísnější akci, než brána pustila, odmítne.
     *
     * @return class-string
     */
    public function riskType(): string;

    /**
     * Zákazník, kterého se volání týká, z cílového agregátu, který nástroj načte (zákazník zakázky
     * termínu), nikdy přímo z argumentu modelu; `null` = volání bez zákazníka. Rozsah povolení
     * ale dává režim tahu ({@see TurnMode::scope()}): v rozhovoru se zákazníkem B volání, o kterém
     * nástroj tvrdí zákazníka A, brána odmítne (review #348 S2). Nástroj podle zákazníka tahu
     * rozhodovat nemusí.
     *
     * Rozsah nese strop verdiktu z brány (#344) a `Actions::run` u akce, která zákazníka deklaruje
     * (`ConcernsCustomer`, zákazník z načteného agregátu), ověří, že je to tentýž zákazník; jinak
     * ji odmítne a nic neprovede. Nástroj aktéra nestaví ani strop nemění: jedná jen s aktérem
     * z {@see ToolRun::actor()} (architektonický test).
     */
    public function person(ToolCall $call, AssistantTurn $turn): ?string;

    /**
     * Návrh místo provedení (brána rozhodla „navrhni“ nebo „proveď a oznam“): subjekt návrhu,
     * shrnutí pro řemeslníka a odložený příkaz, který po souhlasu volání provede. Volný
     * nástroj, který se nikdy nenavrhuje, vrací `null`. Nástroj, který návrh skládá z ověřeného
     * obsahu (odpověď zákazníkovi po kontrole, #630), vrátí výsledek pro model, když obsah
     * neprošel: návrh pak nevznikne.
     */
    public function defer(ToolCall $call, ToolRun $run): Deferral|ToolOutcome|null;

    /**
     * Režimy, ve kterých model nástroj dostane.
     *
     * @return list<AssistantMode>
     */
    public function modes(): array;

    /**
     * Provede volání, které brána pustila. Po pádu tahu se volá znovu se stejným klíčem:
     * čtecí nástroj čte aktuální stav, zápisový jde přes `Actions::run` s `$run->idempotencyKey`,
     * takže vrátí uložený výsledek a nic neprovede podruhé. Text pro model skládá z výsledku
     * deterministicky, u přehraného stejně jako poprvé.
     */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome;
}
