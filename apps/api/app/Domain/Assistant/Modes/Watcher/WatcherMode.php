<?php

namespace App\Domain\Assistant\Modes\Watcher;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\Effort;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\TurnFallback;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\ModeContext;
use App\Domain\Assistant\Modes\ThinkingMode;
use App\Domain\Assistant\Modes\TurnScope;
use App\Domain\Assistant\Modes\Watcher\Conversation\TradesmanNote;
use App\Domain\Assistant\Modes\Watcher\Decisions\Actions\RecordDecision;
use App\Domain\Assistant\Modes\Watcher\Decisions\AssistantDecision;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionKind;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionReason;
use App\Domain\Assistant\Starts\Cue\CueStart;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Tools\StaySilent\StaySilentTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Assistant\TurnFinish;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Rooms\InitiatedBy;
use App\Support\Tenancy\CompanyContext;
use Closure;

/**
 * Režim Hlídač (CONTEXT: Hlídač, Myslící tah; ADR 0044): parťák se sám od sebe zamyslí nad tím, co
 * se stalo, a sám vyhodnotí, jestli se ozvat. Tah začíná z podnětů subjektu ({@see CueStart}, #1093),
 * zprávy ho nespouští ({@see sources()} je prázdné).
 *
 * Tah skončí právě jedním rozhodnutím (#1094, ADR 0044): `stay_silent` nebo `revisit_at`, a když tah
 * jednal (návrh řemeslníkovi, stažení vlastní karty) bez nich, zapíše se `acted` ({@see finish()}). Bez rozhodnutí i na stropu
 * volání dostane jedno vynucené volání se schématem `stay_silent` ({@see answerTool()}); když ani to
 * nevyjde, tah skončí zálohou, nikomu nic nepředá a zapíše mlčení `no_decision` ({@see afterFallback()}).
 *
 * Podrežim `background` (porada, 0 zpráv zákazníkovi) dnes platí sám: Hlídač nástroj pro psaní zákazníkovi
 * nemá. TODO(#263): porada ho zapne, až Hlídač zákazníkovi psát začne (#227).
 *
 * TODO(#227): nad tvrdým stropem útraty myslící tah nepředá #36 žádnou zprávu zákazníkovi (zakladatel u #196).
 *   Dnes to drží jen to, že Hlídač nástroj pro zákazníka nemá; jeho nástroj pro zákazníka se nad tvrdým
 *   stropem nesmí nabídnout ani provést. `WatcherSpendingCapTest` drží pevný seznam nástrojů Hlídače, takže
 *   nový nástroj je vědomé rozhodnutí o tvrdém stropu.
 *
 * S řemeslníkem mluví Hlídač otázkou (`ask_for_decision`) a oznámením (`notify_tradesman`), obojí bez schválení
 * (#1157). Obojí smí i nad tvrdým stropem: jde řemeslníkovi, ne zákazníkovi (#196), a nestojí nic navíc. Svou kartu,
 * která přestala platit, vezme zpátky (`withdraw_own_proposal`, #1171) a větu k tomu nechá řemeslníkovi v Rozhovoru
 * ({@see handOver()}).
 */
final readonly class WatcherMode implements ThinkingMode
{
    public function __construct(private TurnJournal $journal, private TradesmanNote $note) {}

    public function name(): string
    {
        return AssistantMode::Watcher->value;
    }

    public function mode(): AssistantMode
    {
        return AssistantMode::Watcher;
    }

    /** Parťák sám za sebe; aktéra myšlení přinese TODO(#192). */
    public function actor(AssistantTurn $turn): Actor
    {
        return Actor::assistant($turn->companyId);
    }

    /** Subjekt nemusí být člověk; rozsah určí nástroj z cílového agregátu. */
    public function scope(AssistantTurn $turn): TurnScope
    {
        return TurnScope::byTool();
    }

    /**
     * Hlídač za žádného člena nejedná: jen paměť firmy.
     * TODO(#192): až bude vědět, do čího rozhovoru píše, je posluchačem ten člen (`member`).
     */
    public function memoryAudience(AssistantTurn $turn): MemoryAudience
    {
        return MemoryAudience::firm();
    }

    /**
     * Vysoká záchranná pojistka (#1272, rozhodnutí zakladatele 21. 11. 2026: ochrana proti zacyklení není nízký počet
     * volání): porada s přehledem, otázkami a upozorněními na jednotlivé věci se do ní vejde. Číslo je odhad, zpřesní se
     * z `cost_microusd` po zkoušce.
     *
     * TODO(#1273): hlavní ochranou mají být peníze tahu (rozpočet v penězích před dalším voláním modelu).
     * TODO(#1275): a detekce opakovaného volání se stejným vstupem a výsledkem.
     * TODO(#1274): jedna pojistka kol v jádru nahradí `toolCallLimit()` v rozhraní režimu.
     */
    public function toolCallLimit(): int
    {
        return 20;
    }

    /** Od tolika volání výsledky nástrojů tlačí Hlídače k rozhodnutí; nic se nezakazuje (jako u zákazníka, #1189). */
    public function toolCallAdvice(): int
    {
        return 6;
    }

    public function toolCallNotice(): string
    {
        return sprintf('Obvykle ti na zamyšlení stačí %d volání nástrojů. Nic se ti nezakazuje, po nich ale výsledky nástrojů připomínají, ať zamyšlení dokončíš rozhodnutím. Při %d voláních tah skončí jako zacyklený a co se do nich nevejde, se ztratí.', $this->toolCallAdvice(), $this->toolCallLimit());
    }

    public function toolCallReminder(int $calls, int $left): string
    {
        return sprintf('V tomto tahu máš za sebou %d volání nástrojů, obvyklých je %d, do pojistky zbývá %d (po ní tah skončí zapsaným rozhodnutím). Dokonči zamyšlení: udělej, co je potřeba, vrať se k věci později, nebo mlč. Nástroje dál fungují a vrací všechna data; zavolej další jen tehdy, když bez něj nejde rozhodnout správně.', $calls, $this->toolCallAdvice(), $left);
    }

    /**
     * Na stropu volání totéž jako na konci tahu ({@see conclusion()}): tah, který jednal, zapíše `acted`, jinak
     * vynucené rozhodnutí místo zálohy (tabulka testů #224, řádek „volání nad pojistkou“).
     */
    public function atToolLimit(AssistantTurn $turn): TurnFinish
    {
        return $this->conclusion($turn);
    }

    /**
     * Vynucené rozhodnutí je mlčení s důvodem (rozhodnutí orchestrátora 16. 11. 2026): jediné, co jde
     * vynutit bez dalšího zjišťování. `revisit_at` nad stropem brána odmítne jako jiný nástroj.
     */
    public function answerTool(): string
    {
        return StaySilentTool::NAME;
    }

    public function instructions(): string
    {
        return (string) file_get_contents(__DIR__.'/instructions.md');
    }

    /**
     * Za subjektem jeho složka (#1146): kdo to je, co je otevřené a co se dělo; myslící režim ji žádá sám za sebe
     * (#1158). Z kontejneru až tady: složka přes otevřené návrhy (`ProposalTypes` → `ApprovalType` →
     * `CustomerReplyCommand` → `TurnOrigins`) závisí na registru režimů, injekce do konstruktoru by byla kruh.
     */
    public function context(AssistantTurn $turn, TurnInputs $inputs): ModeContext
    {
        return new ModeContext(afterSubject: [app(Dossier::class)->for($this, $turn)]);
    }

    public function thinking(): Thinking
    {
        return Thinking::Off;
    }

    public function effort(): Effort
    {
        return Effort::Low;
    }

    public function parallelToolCalls(): bool
    {
        return false;
    }

    /** Vstupy z běhu tahu nebere (`TurnMode::takesInputsMidTurn()`). */
    public function takesInputsMidTurn(): bool
    {
        return false;
    }

    public function seesPendingQuestions(): bool
    {
        return false;
    }

    public function sources(): array
    {
        return [];
    }

    /** Vstupem jsou čekající podněty subjektu, ne zprávy. */
    public function startsFrom(): string
    {
        return CueStart::TRIGGER;
    }

    /** Myšlení má vlastního workera, ať nezdrží odpověď zákazníkovi. */
    public function queue(): string
    {
        return 'watcher';
    }

    /** Co parťák z myšlení navrhne, zahájil sám. */
    public function proposalOrigin(): InitiatedBy
    {
        return InitiatedBy::Assistant;
    }

    /**
     * Karta z myšlení v žádném rozhovoru nevznikla, stejně jako karta z rozhovoru se zákazníkem: kdo ji vyřídil,
     * se Báry na ni může dál ptát, tak výsledek patří do jeho rozhovoru (#802, #1158).
     */
    public function cardOutcomeGoesToDecider(): bool
    {
        return true;
    }

    /** Myšlení nikdo živě nečte. */
    public function stream(AssistantTurn $turn): ?Closure
    {
        return null;
    }

    /**
     * Větu, kterou volání nechává řemeslníkovi, zapíše do jeho Rozhovoru ({@see TradesmanNote}) a modelu k výsledku
     * po pravdě doplní, jestli tam je. Ostatní výsledky beze změny.
     */
    public function handOver(AssistantTurn $turn, string $callKey, ToolOutcome $outcome): ToolOutcome
    {
        if ($outcome->conversationNote === null || $outcome->isError) {
            return $outcome;
        }

        return $outcome->saying("{$outcome->text} {$this->note->leave($turn, $callKey, $outcome->conversationNote)}");
    }

    /** Konec tahu: právě jedno rozhodnutí ({@see conclusion()}). Nikomu nic nepředá. */
    public function finish(TurnEnd $end): TurnFinish
    {
        return $this->conclusion($end->turn);
    }

    /** Zákazník z myšlení nikdy nedostane šablonu předání (ADR 0044). */
    public function notifiesCustomer(AssistantTurn $turn, TurnInputs $inputs): bool
    {
        return false;
    }

    /**
     * Myšlení nikomu odpověď nedluží: po záloze řemeslník nemá co přebírat a předání nevznikne
     * (nad zakázkou ani firmou by ho ani nešlo založit).
     */
    public function answered(AssistantTurn $turn): bool
    {
        return true;
    }

    public function fallBack(AssistantTurn $turn, TurnInputs $inputs, TurnFallback $fallback): void {}

    /**
     * Tah skončil zálohou bez rozhodnutí: zapíše mlčení `no_decision`, ať Bára příště ví, že nad
     * podněty nerozhodla. Rozhodnutí, které tah už zapsal, zůstane (jedno na tah, {@see RecordDecision}).
     * Subjekt, který mezitím zmizel, rozhodnutí odmítne; pak není k čemu ho psát.
     */
    public function afterFallback(AssistantTurn $turn): void
    {
        $this->record($turn, DecisionKind::Silent, DecisionReason::NoDecision, 'no_decision');
    }

    /**
     * Právě jedno rozhodnutí, na konci tahu i na stropu volání: zapsané nástrojem rozhodnutí stačí. Tah, který
     * jednal (volání nástroje založilo návrh, nebo vzalo zpátky vlastní kartu) a nerozhodl, zapíše `acted` s tím
     * návrhem a důvodem `other` (rozhodnutí orchestrátora 16. 11. 2026, u stažení 18. 11. 2026 v #1171). Jinak chce
     * vynucené volání `stay_silent`; když nevyjde, záloha
     * má vždy důvod `no_decision` a zapíše mlčení `no_decision` ({@see afterFallback()}).
     */
    private function conclusion(AssistantTurn $turn): TurnFinish
    {
        if (CompanyContext::run($turn->companyId, fn () => AssistantDecision::query()->where('turn_id', $turn->id)->exists())) {
            return TurnFinish::done();
        }
        $proposalId = $this->journal->steps($turn)->proposalActedOn();
        if ($proposalId === null) {
            return TurnFinish::answer(FallbackReason::NoDecision);
        }
        $this->record($turn, DecisionKind::Acted, DecisionReason::Other, 'acted', $proposalId);

        return TurnFinish::done();
    }

    /**
     * Zapíše rozhodnutí tahu pod klíčem `turn:{turn_id}:{$key}`. Den firmy ze začátku tahu, ne z „teď“:
     * opakovaný konec přes půlnoc má týž vstup pod týmž klíčem.
     */
    private function record(AssistantTurn $turn, DecisionKind $kind, DecisionReason $reason, string $key, ?string $proposalId = null): void
    {
        $localDate = CompanyContext::run($turn->companyId, fn () => (string) TurnClock::timezone()->localDate($turn->startedAt));

        app(Actions::class)->run($this->actor($turn), new RecordDecision(
            $turn->id, $turn->subjectType, $turn->subjectId, $kind, $reason, $localDate, proposalId: $proposalId,
        ), "turn:{$turn->id}:{$key}");
    }
}
