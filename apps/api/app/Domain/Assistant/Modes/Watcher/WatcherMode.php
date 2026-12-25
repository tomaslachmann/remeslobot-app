<?php

namespace App\Domain\Assistant\Modes\Watcher;

use App\Domain\Actions\Actor;
use App\Domain\Ai\Effort;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Assistant\Fallbacks\TurnFallback;
use App\Domain\Assistant\Modes\ActsOnTradesmanAnswer;
use App\Domain\Assistant\Modes\ModeContext;
use App\Domain\Assistant\Modes\ThinkingMode;
use App\Domain\Assistant\Modes\TurnScope;
use App\Domain\Assistant\Modes\Watcher\Answers\AnsweringMember;
use App\Domain\Assistant\Modes\Watcher\Conversation\TradesmanNote;
use App\Domain\Assistant\Modes\Watcher\Decisions\TurnConclusion;
use App\Domain\Assistant\Modes\Watcher\Opening\WatcherOpening;
use App\Domain\Assistant\Starts\Cue\CueStart;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Subjects\WakesOtherSubjects;
use App\Domain\Assistant\Tools\ConditionalOffer;
use App\Domain\Assistant\Tools\StaySilent\StaySilentTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Assistant\TurnFinish;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Rooms\InitiatedBy;
use Closure;

/**
 * Režim Hlídač (CONTEXT: Hlídač, Myslící tah; ADR 0044): parťák se sám od sebe zamyslí nad tím, co
 * se stalo, a sám vyhodnotí, jestli se ozvat. Tah začíná z podnětů subjektu ({@see CueStart}, #1093),
 * zprávy ho nespouští ({@see sources()} je prázdné).
 *
 * Tah skončí právě jedním rozhodnutím (#1094, ADR 0044): `stay_silent` nebo `revisit_at`, a když tah
 * jednal (návrh řemeslníkovi, stažení vlastní karty, zpráva zákazníkovi) bez nich, zapíše se `acted` ({@see TurnConclusion}).
 * Bez rozhodnutí i na pojistce kol jádra (`TurnRounds`, #1274) dostane jedno vynucené volání se schématem `stay_silent`
 * ({@see answerTool()}); když ani to nevyjde, tah skončí zálohou, nikomu nic nepředá a zapíše mlčení `no_decision`
 * ({@see TurnConclusion::afterFallback()}).
 *
 * Úkon, který skončí čekajícím krokem (kartou ke schválení), zamyšlení ukončí stejně jako úkon provedený
 * ({@see endsWithWaitingStep()}, #56): model už k téže věci nic dalšího nezavolá, ať úkon držela dohoda, nebo potvrzení
 * v aplikaci. Úroveň dohody tak nemění, co se v zamyšlení stane potom.
 *
 * Zákazníkovi píše Hlídač šablonou z kódu (`send_customer_template`, #227), nebo vlastním textem po kontrole tvrzení,
 * když nic nového neslibuje (`write_customer`, #1281), dohromady nejvýš jednou za tah; pošle ji {@see WatcherDelivery}
 * s původem `assistant`. Nad tvrdým stropem útraty myslící tah zákazníkovi nic nepředá
 * (zakladatel u #196): tah se nad ním nespustí a nástroj zprávu odmítne, když tah strop přejde uprostřed. Tahu, který
 * nad ním začne (ranní porada), se nástroje se zprávou zákazníkovi nenabízí ({@see ConditionalOffer}).
 * `WatcherSpendingCapTest` drží pevný seznam nástrojů Hlídače, takže každý další nástroj je vědomé rozhodnutí o tvrdém
 * stropu.
 *
 * Podrežim `background` (porada, 0 zpráv zákazníkovi) drží subjekt: porada nad celou firmou zákazníka subjektu nemá
 * a `send_customer_template` tam vrátí `NO_CUSTOMER`; drží to `CompanyBriefingTest`.
 *
 * TODO(#495): rytmus dne (#76) chce drobnosti až cestou („ozvu se, až nastartuješ“, návrh 9a). Signál, že řemeslník
 *   vyjel, dá až mobil a další zastávka; do té doby je ranní porada říká na konci přehledu dne (`instructions.md`).
 *
 * S řemeslníkem mluví Hlídač otázkou (`ask_for_decision`) a oznámením (`notify_tradesman`), obojí bez schválení
 * (#1157). Obojí smí i nad tvrdým stropem: jde řemeslníkovi, ne zákazníkovi (#196), a nestojí nic navíc. Svou kartu,
 * která přestala platit, vezme zpátky (`withdraw_own_proposal`, #1171) a větu k tomu nechá řemeslníkovi v Rozhovoru
 * ({@see handOver()}).
 */
final readonly class WatcherMode implements ActsOnTradesmanAnswer, ThinkingMode
{
    public function __construct(private TurnConclusion $conclusion, private TradesmanNote $note) {}

    public function name(): string
    {
        return AssistantMode::Watcher->value;
    }

    public function mode(): AssistantMode
    {
        return AssistantMode::Watcher;
    }

    /**
     * Parťák sám za sebe, na straně zákazníka: tah čte i text zákazníka (podnět, složka). Za člena jedná jen volání,
     * které navazuje na jeho odpověď na kartu ({@see answerActor()}, #1927).
     */
    public function actor(AssistantTurn $turn): Actor
    {
        return Actor::assistant($turn->companyId);
    }

    /**
     * Po odpovědi člena na kartu Hlídače jedná volání za něj, stejně jako v rozhovoru (#1927; zakladatel 11. 12. 2026:
     * „ty asi nechapes ze watcher je "vedomi" bary co pracuje kdyz ona spi - je to porad bara“). Co je jeho odpověď
     * pro tenhle tah a zakázku, ověří kód ({@see AnsweringMember}).
     */
    public function answerActor(AssistantTurn $turn, string $cardId, string $jobId, ?string $personId = null): ?Actor
    {
        // Z kontejneru až tady: návrhy (druhy, subjekty, původ tahu) závisí na registru režimů, a tedy i na Hlídači.
        $member = app(AnsweringMember::class)->of($turn, $cardId, $jobId, $personId);

        return $member === null ? null : Actor::assistantFor($turn->companyId, $member);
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
     * Od tolika volání výsledky nástrojů tlačí Hlídače k rozhodnutí; nic se nezakazuje (jako u zákazníka, #1189).
     * Počet volání neomezuje (#1272, rozhodnutí zakladatele 21. 11. 2026: ochrana proti zacyklení není nízký počet
     * volání): peníze tahu hlídá strop útraty tahu (`TurnBudget`, #1273), opakované volání brána (`RepeatedCallGuard`,
     * #1275) a zacyklení pojistka kol jádra (`TurnRounds`, #1274).
     */
    public function toolCallAdvice(): int
    {
        return 6;
    }

    public function toolCallNotice(): string
    {
        return sprintf('Obvykle ti na zamyšlení stačí %d volání nástrojů. Nic se ti nezakazuje, po nich ale výsledky nástrojů připomínají, ať zamyšlení dokončíš rozhodnutím.', $this->toolCallAdvice());
    }

    /** TODO(#746): texty pro model se ladí s evaly. */
    public function toolCallReminder(int $calls): string
    {
        return sprintf('V tomto tahu máš za sebou %d volání nástrojů, obvyklých je %d. Dokonči zamyšlení: udělej, co je potřeba, vrať se k věci později, nebo mlč. Nástroje dál fungují a vrací všechna data; zavolej další jen tehdy, když bez něj nejde rozhodnout správně.', $calls, $this->toolCallAdvice());
    }

    /** Na pojistce kol totéž jako na konci tahu ({@see TurnConclusion::conclude()}). */
    public function atRoundGuard(AssistantTurn $turn): TurnFinish
    {
        return $this->conclusion->conclude($turn, $this->actor($turn));
    }

    /**
     * Vynucené rozhodnutí je mlčení s důvodem (rozhodnutí orchestrátora 16. 11. 2026): jediné, co jde
     * vynutit bez dalšího zjišťování. Vynucené volání má jen schéma `stay_silent`.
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
     * Před subjektem věta o představení, které začne zprávu zákazníkovi ({@see WatcherOpening}, #2033). Za subjektem jeho složka
     * (#1146): kdo to je, co je otevřené a co se dělo; myslící režim ji žádá sám za sebe
     * (#1158). Z kontejneru až tady: složka přes otevřené návrhy (`ProposalTypes` → `ApprovalType` →
     * `CustomerReplyCommand` → `TurnOrigins`) závisí na registru režimů, injekce do konstruktoru by byla kruh.
     */
    public function context(AssistantTurn $turn, TurnInputs $inputs): ModeContext
    {
        return new ModeContext(beforeSubject: array_filter([app(WatcherOpening::class)->of($turn)], 'is_string'), afterSubject: [app(Dossier::class)->for($this, $turn)]);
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

    /**
     * Zprávu z myšlení, kterou řemeslník schválí na kartě, pošle Bára s jeho souhlasem jako z rozhovoru s ním: hned, v noci
     * karta nabídne „Ráno v …“ a do stropu se nepočítá (zakladatel 23. 12. 2026: „Odejde hned jako z rozhovoru
     * (Doporučeno)“). Platí pro vlastní text i šablonu; zákazy zákazníka je drží dál (`held_as_assistant`). Co Hlídač
     * pošle bez karty, má původ `assistant` (`WatcherWriting::origin()`).
     */
    public function proposalOrigin(): InitiatedBy
    {
        return InitiatedBy::Tradesman;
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
     * Zákazníkovi jde jen šablona nebo text po kontrole z výsledku volání ({@see WatcherDelivery}). Větu, kterou volání nechává řemeslníkovi,
     * zapíše do jeho Rozhovoru ({@see TradesmanNote}) a modelu k výsledku po pravdě doplní, jestli tam je. Založený čekající
     * krok zamyšlení ukončí ({@see endsWithWaitingStep()}). Ostatní výsledky beze změny.
     */
    public function handOver(AssistantTurn $turn, string $callKey, ToolOutcome $outcome): ToolOutcome
    {
        $outcome = app(WatcherDelivery::class)->handOver($this->actor($turn), $turn, $callKey, $outcome);
        if ($this->endsWithWaitingStep($turn, $outcome)) {
            $outcome = $outcome->endingTurn();
        }
        if ($outcome->handover->conversationNote === null || $outcome->isError) {
            return $outcome;
        }

        return $outcome->saying("{$outcome->text} {$this->note->leave($turn, $callKey, $outcome->handover->conversationNote)}");
    }

    /**
     * Založilo tohle volání čekající krok a je zamyšlení u jedné věci (člověk, zakázka)? Pak je věc u řemeslníka a zamyšlení
     * končí; rozhodnutí `acted` s kartou zapíše {@see finish()}. Porada ({@see WakesOtherSubjects}) jde přes víc věcí a pokračuje další.
     * Výsledek o kartě, která čekala už dřív, tah nekončí: nic neudělal, Hlídač se rozhodne sám. Otázka řemeslníkovi čekající
     * krok nemá: po ní smí zákazníkovi napsat, že se zeptal.
     */
    private function endsWithWaitingStep(AssistantTurn $turn, ToolOutcome $outcome): bool
    {
        $waiting = $outcome->cards->waitingId;

        return $waiting !== null && $waiting === $outcome->proposalId
            && ! app(TurnSubjects::class)->get($turn->subjectType) instanceof WakesOtherSubjects;
    }

    /** Konec tahu: právě jedno rozhodnutí ({@see TurnConclusion::conclude()}). Nikomu nic nepředá. */
    public function finish(TurnEnd $end): TurnFinish
    {
        return $this->conclusion->conclude($end->turn, $this->actor($end->turn));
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

    /** Záloha bez rozhodnutí zapíše mlčení `no_decision` ({@see TurnConclusion::afterFallback()}). */
    public function afterFallback(AssistantTurn $turn): void
    {
        $this->conclusion->afterFallback($turn, $this->actor($turn));
    }
}
