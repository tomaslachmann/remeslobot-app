<?php

namespace App\Domain\Assistant\Modes;

use App\Domain\Actions\Actor;
use App\Domain\Ai\Effort;
use App\Domain\Ai\Stream\Event;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\TurnFallback;
use App\Domain\Assistant\Internal\TurnRounds;
use App\Domain\Assistant\Starts\TurnStart;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Assistant\TurnFinish;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Rooms\InitiatedBy;
use App\Support\Registry\Named;
use Closure;

/**
 * Modul režimu tahu ({@see AssistantMode}) v podsložce `Modes/<Režim>`, registrovaný pod
 * {@see AssistantServiceProvider::MODES}; jméno modulu je hodnota režimu. Jádro tahu se podle
 * režimu nevětví: rada k počtu volání, instrukce (vrstva 3 kontextu), nastavení modelu, kanály, ze
 * kterých režim tah spouští, kam jde stream odpovědi, kam bloky z nástrojů a co s odpovědí na
 * konci, říká modul.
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
     * Posluchač paměti: před kým Bára v tahu mluví, a tedy co si před ním smí vybavit
     * ({@see MemoryAudience}; návrh vybavování v #285). Režim ho říct musí, žádný výchozí není:
     * kdo o posluchači mlčí, ten by paměť řemeslníka mohl pustit k zákazníkovi.
     */
    public function memoryAudience(AssistantTurn $turn): MemoryAudience;

    /**
     * Od kolika volání nástrojů výsledky tlačí model, aby tah dokončil (zákazník odpovědí, Hlídač rozhodnutím), nebo `null` = netlačí.
     * Je to jen rada: nic nezakazuje a nic nezamlčuje, nástroje dál vracejí data. Rozhodnutí zakladatele k #1189 a #1272:
     * „nemůžeme odepřít informace“. Počet volání režim neomezuje; proti zacyklení je jedna pojistka kol v jádru
     * ({@see TurnRounds}, #1274), kterou model neslyší, rozpočet tahu v penězích (#1273) a detekce opakování (#1275).
     */
    public function toolCallAdvice(): ?int;

    /**
     * Věta do instrukcí režimu o radě ({@see toolCallAdvice()}); prázdná, když rada není. O pojistce kol nemluví.
     * Text dává režim: mluví o jeho konci tahu (odpověď zákazníkovi, rozhodnutí Hlídače).
     */
    public function toolCallNotice(): string;

    /**
     * Připomínka za výsledkem nástroje po {@see toolCallAdvice()} voláních: `$calls` volání za sebou. Počet do pojistky
     * kol nenese (model ho neslyší jako rozpočet). Prázdná, když rada není.
     */
    public function toolCallReminder(int $calls): string;

    /**
     * Jak tah skončí, když dojde na pojistku kol jádra ({@see TurnRounds}): zálohou
     * ({@see TurnFinish::fallBack()}), nebo jedním vynuceným voláním se schématem nástroje na odpověď
     * a zálohou až po něm ({@see TurnFinish::answer()}). Invariant odchozí zprávy (návrh §1.3) říká,
     * který konec režim na pojistce má; jádro se podle režimu nevětví. Stejně jako {@see finish()} smí
     * vrátit i {@see TurnFinish::done()} a smí zapisovat (Hlídač tu zapíše `acted`); jádro ho volá až
     * po kontrole zrušení tahu a po pádu znovu, takže zápis musí být idempotentní pod klíčem tahu.
     */
    public function atRoundGuard(AssistantTurn $turn): TurnFinish;

    /**
     * Nástroj, kterým režim odpovídá: provedené volání se do rady ({@see toolCallAdvice()}) nepočítá a jádro
     * ho smí vynutit i na pojistce kol ({@see atRoundGuard()}), aby odpověď měla místo vždycky (kolik pokusů,
     * hlídá nástroj). Volání odpovědi, které brána odmítla, a jiný nástroj se do rady počítají.
     * `null` = režim takový nástroj nemá.
     */
    public function answerTool(): ?string;

    /** Krátký blok instrukcí režimu (vrstva 3), stejný pro všechny firmy. */
    public function instructions(): string;

    /**
     * Co režim přidá do kontextu tahu za firmu (vrstva 4) a kolem popisu subjektu (vrstva 5). Jen
     * režim se zákazníkem má scénář a větu o začátku odpovědi, jen myslící tah složku subjektu;
     * režim bez vlastních částí použije {@see NoModeContext}. Čte ve firmě tahu z `CompanyContext::run()`
     * volajícího.
     *
     * TODO(#45): scénář dostane hovor, až bude mít modul režimu.
     * TODO(#1281): scénář dostane Hlídač, až bude zákazníkovi psát vlastní text po kontrole tvrzení.
     */
    public function context(AssistantTurn $turn, TurnInputs $inputs): ModeContext;

    public function thinking(): Thinking;

    /** `null` = výchozí úsilí z konfigurace. */
    public function effort(): ?Effort;

    /**
     * Smí model v jedné odpovědi volat víc nástrojů? V režimech zákazníka ne: požadavek jde
     * poskytovateli a každé další volání téže odpovědi brána odmítne.
     */
    public function parallelToolCalls(): bool;

    /**
     * Vidí tah čekající otázky řemeslníkovi ke svému subjektu a smí na ně odkázat (`waiting_for`,
     * `replaces`)? Zákazník se může ptát znovu a doplňovat; ostatní režimy to nepotřebují (#397).
     */
    public function seesPendingQuestions(): bool;

    /**
     * Vezme tah nové vstupy subjektu i za běhu, před dalším voláním modelu po výsledcích nástrojů
     * (#844)? V rozhovoru s řemeslníkem ano: co dopíše, patří k témuž tahu a odpověď je jedna.
     * V režimech zákazníka ne: invariant „právě jedna zpráva za tah“ (návrh §1.3).
     */
    public function takesInputsMidTurn(): bool;

    /**
     * Zdroje vstupů režimu: kanály místnosti (jména z registru kanálů), ze kterých tah bere
     * vstupy a jejichž příchozí zpráva spouští asynchronní tah v tomto režimu. Prázdné = režim
     * zprávy místnosti nespouštějí (hovor běží synchronně, #45).
     *
     * @return list<string>
     */
    public function sources(): array;

    /**
     * Podnět, ze kterého začíná nový tah režimu (`assistant_turns.trigger`): jméno startu v registru
     * startů ({@see TurnStart}), který říká, s čím tah začne a jestli na další tah něco čeká (#1093).
     */
    public function startsFrom(): string;

    /** Fronta workerů (`config/queue.php`), ve které běží joby tahů režimu. */
    public function queue(): string;

    /**
     * Nejvolnější původ odchozí zprávy, který smí nést návrh založený tahem v tomto režimu
     * (rozhovor se zákazníkem `reply`, diktát, rozhovor s řemeslníkem i myšlení `tradesman`, jinak `assistant`).
     * Původ z obsahu návrhu ho nepřekročí (review #186, S3).
     */
    public function proposalOrigin(): InitiatedBy;

    /**
     * Patří karta z tahu v tomto režimu po vyřízení do rozhovoru toho, kdo ji vyřídil (#802)? Tah nad
     * místností v žádném rozhovoru s řemeslníkem neběžel, ale kdo s Bárou kartu vyřídil, s ní o ní dál
     * mluví. Karta z rozhovoru s řemeslníkem má místo tam, kde vznikla, proto tam `false`.
     */
    public function cardOutcomeGoesToDecider(): bool;

    /**
     * Kam jdou události streamu odpovědi modelu, jak přicházejí (návrh §1.7): `text_delta` jen
     * řemeslníkovi v aplikaci, zákazníkovi nikdy (dostane až celou zprávu po kontrole, §1.3).
     * `null` = režim nestreamuje. Příjemce nesmí vyhodit: stream je jen zrychlení, odpověď platí
     * až uložená. Po `restarted` začíná odpověď znovu: příjemce zahodí, co z ní zatím drží, takže
     * dál smí předat jen to, co mu nová odpověď přepíše.
     *
     * @return (Closure(Event): void)|null
     */
    public function stream(AssistantTurn $turn): ?Closure;

    /**
     * Výsledek volání nástroje s tím, co podává (blok `ToolOutcome::$handover->block`, odpověď po kontrole
     * `ToolOutcome::$handover->reply`): režim to předá, kam patří (řemeslníkovi do rozhovoru, zákazníkovi),
     * nebo nikam. Vrátí výsledek, který se zapíše do kroku a dostane ho model: vstup beze změny, nebo
     * chybu, když předání odmítli. `$callKey` je klíč volání (`turn:{turn_id}:{krok}:{index}`); po pádu
     * tahu se volá znovu se stejným klíčem, proto předává idempotentně.
     */
    public function handOver(AssistantTurn $turn, string $callKey, ToolOutcome $outcome): ToolOutcome;

    /**
     * Konec tahu: model odpověděl bez volání nástrojů, nebo volání tah ukončilo
     * ({@see ToolOutcome::$endsTurn}). Modul předá, co režim předává (invariant
     * odchozí zprávy, návrh §1.3), nebo vrátí důvod zálohy ({@see FallbackReason}), když odpověď předat
     * nemůže; zálohu pak obslouží jádro. Odpověď bez volání nástrojů smí vrátit Báře s výtkou
     * ({@see TurnFinish::retry()}, #923): jádro ji pošle jako další zprávu tahu a odpověď, která
     * přijde, skončí zase tady; kolikrát vracet, hlídá modul podle {@see TurnEnd::$returned}. Nad pevný
     * strop jádra (`TurnLoop::MAX_RETURNED_ANSWERS`) jádro další pokus nepustí a tah skončí zálohou.
     * Odpověď bez volání nástrojů smí místo toho chtít podle schématu nástroje na odpověď
     * ({@see TurnFinish::answer()}, {@see answerTool()}): jádro ji vynutí nejvýš jednou za tah.
     * Po pádu se může zavolat znovu se stejným koncem, proto předává idempotentně (klíče z `TurnKey`).
     */
    public function finish(TurnEnd $end): TurnFinish;

    /**
     * Dostane zákazník při záloze od režimu zprávu (šablonu předání)? Rozhodne se předem, aby
     * návrh předání řemeslníkovi říkal pravdu dřív, než zpráva odejde.
     */
    public function notifiesCustomer(AssistantTurn $turn, TurnInputs $inputs): bool;

    /**
     * Předal tah už to, co předat měl? Pak záloha řemeslníkovi předání nezakládá: tah spadl až po
     * odpovědi a nic po ní nezbylo. Rozhoduje, co doopravdy odešlo, ne výsledek volání.
     */
    public function answered(AssistantTurn $turn): bool;

    /**
     * Záloha: co režim předá mimo řemeslníka (zákazníkovi šablonu, kterou zvolí modul důvodu
     * `$fallback`, {@see TurnFallback::customerTemplate()}). Jádro ji volá jen po {@see notifiesCustomer()}
     * = `true` a po návrhu předání řemeslníkovi. Odmítnutí odchozích zpráv je výsledek (zapíše se do
     * logu), ne výjimka. Idempotentní jako {@see finish()}.
     */
    public function fallBack(AssistantTurn $turn, TurnInputs $inputs, TurnFallback $fallback): void;

    /**
     * Tah skončil zálohou, tedy bez {@see finish()}: co režim doplní k tomu, co už v tahu předal
     * (řemeslníkovi přemýšlení k poslednímu bloku). Jádro ji volá při každé záloze, i když zákazník
     * nic nedostane. Idempotentní jako {@see finish()}.
     */
    public function afterFallback(AssistantTurn $turn): void;
}
