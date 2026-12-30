<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Budget\TurnSpendMeter;
use App\Domain\Assistant\Context\ToolCallTally;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\Gate\ToolGate;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\RepeatedCalls\Fingerprint;
use App\Domain\Assistant\RepeatedCalls\RepeatedCallGuard;
use App\Domain\Assistant\StepLog\DirectWrites\RecordDirectWrite;
use App\Domain\Assistant\StepLog\RejectedCallSteps;
use App\Domain\Assistant\ToolCrashes\DurableWrites;
use App\Domain\Assistant\ToolCrashes\ToolCrash;
use App\Domain\Assistant\ToolMemory\SnapshotVersions;
use App\Domain\Assistant\ToolMemory\ToolMemory;
use App\Domain\Assistant\Tools\NotesTool;
use App\Domain\Assistant\Tools\OpensEnquiry;
use App\Domain\Assistant\Tools\OwnAttemptLimit;
use App\Domain\Assistant\Tools\PendingNotice;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnNotice;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\WaitingStep\WaitingStepNote;
use App\Domain\Proposals\TurnKey;
use App\Support\Database\NulInJsonb;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Event;
use Throwable;

/**
 * Volání nástrojů jedné odpovědi modelu (návrh §1.3, H3): každé projde bránou, rozhodnutí se
 * uloží jako krok dřív, než se podle něj jedná, a provede ho modul rozhodnutí s klíčem
 * `turn:{turn_id}:{krok}:{index}`. Po obnově se rozhodnutí bere z kroku (brána znovu
 * nerozhoduje) a volání se provede znovu se stejným klíčem: čtecí nástroj čte aktuální stav,
 * zápisový dostane uložený výsledek z `Actions::run`. Chybějící krok `tool_result` se doplní.
 * Co volání podává (blok, odpověď po kontrole), předá režim ({@see TurnMode::handOver()}) se stejným
 * klíčem. Do kroku `tool_result` a modelu jde výsledek, který režim vrátí: když předání odmítli, chyba.
 * Odložené oznámení řemeslníkovi ({@see PendingNotice}, „proveď a oznam“) se založí až po předání a jen
 * když předání neskončilo chybou (#227); obnovený tah ho pod klíčem volání nezaloží podruhé ({@see TurnNotice}).
 * Týká-li se výsledek člověka nebo zakázky, Báře se k němu vybaví, co o nich ví ({@see TouchedMemories}).
 * Výsledek s čekající kartou dostane fakt, na co čeká, a její id ({@see WaitingStepNote}): jedno místo pro každý nástroj.
 * Příkaz, který `Actions::run` odmítl, je v deníku krok „zahodil“ ({@see RejectedCallSteps}); přímý zápis, který prošel, krok „udělal“
 * ({@see RecordDirectWrite}, #1606). Výsledek volání, které brána pustila, se uloží do paměti nástrojů ({@see ToolMemory}, #1660),
 * ze které ho další tah režimu s pamětí dostane jako data. Čeho se výsledek týká a od které hranice čtení, se zjistí jednou
 * ({@see SnapshotVersions}, #2373): hranice před během nástroje, záznamy po něm; dostane to paměť nástrojů i stopa kroku.
 * Neočekávaná výjimka rozhodnutí, které nic trvale nezapsalo ({@see DurableWrites}), se vrátí modelu jako chyba a do paměti
 * nástrojů nejde; výjimka infrastruktury, po uloženém zápisu nebo ve volání, které už běželo v dřívějším pokusu tahu,
 * propadne jobu ({@see ToolCrash}, #1713).
 *
 * Počet volání tahu jádro neomezuje (#1274, rozhodnutí zakladatele 21. 11. 2026 „B: peníze + opakování“): zacyklení
 * zastaví pojistka kol v {@see TurnLoop} ({@see TurnRounds}), opakování {@see RepeatedCallGuard}. Počet volání v jedné
 * odpovědi nehlídá nic jiného než ta pojistka (po kolech) a peníze: strop útraty firmy a rozpočet tahu, který počítá
 * i volání stranou (kontrola diktátu, koncept odpovědi; {@see TurnSpendMeter}, #196) a čte se před dalším voláním modelu tahu.
 * V režimu bez paralelních volání brána každé další volání téže odpovědi odmítne (návrh §1.7: odpověď se vždy ověří
 * lokálně); model dostane výsledek ke každému volání, jen se neprovede. Nástroj na odpověď ({@see TurnMode::answerTool()})
 * nejde ani s dalším voláním v téže odpovědi: tah by jím skončil a volání za ním by se tiše ztratilo. Odpověď na prvním
 * místě se proto odmítne i s voláním za ní a model je zopakuje po jednom; za jiným voláním se odmítne jen ona.
 *
 * Za koho volání jedná, určí {@see CallActor} pro každé volání zvlášť, stejně jako pro třídu rizika brány (#1927).
 *
 * Třetí stejné volání téhož nástroje se stejným vstupem a výsledkem brána odmítne ({@see RepeatedCallGuard}, #1275).
 *
 * @phpstan-import-type Recall from TouchedMemories
 */
final readonly class ToolCalls
{
    public const string ONE_PER_REPLY = 'Na jednu odpověď smíš volat jen jeden nástroj. Další zavolej v příští odpovědi.';

    public const string UNSAFE_INPUT = NulInJsonb::REASON.' Oprav vstup a zavolej nástroj znovu.';

    public function __construct(
        private ToolGate $gate,
        private GateDecisions $decisions,
        private ToolStepJournal $journal,
        private TouchedMemories $memories,
        private RejectedCallSteps $rejected,
        private RecordDirectWrite $directWrites,
        private TurnTools $tools,
        private RepeatedCallGuard $repeats,
        private TurnNotice $notice,
        private ToolMemory $toolMemory,
        private DurableWrites $writes,
        private CallActor $actors,
        private WaitingStepNote $waitingStep,
        private SnapshotVersions $versions,
    ) {}

    /**
     * @param  list<ToolCall>  $calls  volání odpovědi uložené jako krok `$replySeq`, v jejím pořadí
     * @return array{list<ToolResult>, bool} výsledky a jestli některé volání tah ukončilo ({@see ToolOutcome::$endsTurn})
     */
    public function run(AssistantTurn $turn, TurnMode $mode, int $replySeq, array $calls, TurnSteps $steps): array
    {
        $results = [];
        $endsTurn = false;
        $recalled = $steps->recalled();

        foreach ($calls as $index => $call) {
            $restored = $steps->verdict($replySeq, $index);
            $verdict = $restored ?? $this->decide($turn, $mode, $replySeq, $index, $call, count($calls), $steps);
            [$outcome, $memory] = $this->apply($turn, $mode, $replySeq, $index, $call, $verdict, $steps, $recalled, $restored !== null, array_map(fn (ToolCall $later): string => $later->name, array_slice($calls, $index + 1)));
            $results[] = $this->result($turn, $replySeq, $index, $call, $outcome, $memory);
            $endsTurn = $endsTurn || $outcome->endsTurn;
        }

        return [$results, $endsTurn];
    }

    /**
     * Kolik volání nástrojů se tahu počítá do rady ({@see TurnSteps::countedCalls()}, {@see TurnMode::toolCallAdvice()})
     * a jestli poznámky zaostaly za tahem. Provedené poznámky ({@see NotesTool}) se do rady nepočítají. Pořadí se pozná
     * z kroků tahu, ne z textu.
     *
     * Zaostaly, když po posledním zápisu přišel další provedený krok, nebo když tah zápis ještě nemá a nástroj
     * u poptávky ({@see OpensEnquiry}: nová poptávka, termín, adresa) v něm uspěl (#1197, živé ověření: po podržení
     * termínu zápis chyběl nebo zůstal zastaralý). Jestli zápis přepsat, posoudí model; kód text nečte.
     */
    public function tally(TurnMode $mode, TurnSteps $steps): ToolCallTally
    {
        $notes = $this->notes($mode);
        $counted = $steps->countedCalls($mode->answerTool(), $this->decisions);
        $ran = array_values(array_map(fn (TurnStepRecord $step) => (string) $step->tool_name, array_filter($counted, fn (TurnStepRecord $step) => $this->decisions->get((string) $step->gate_decision)->runsTool())));
        $lastNote = array_key_last(array_filter($ran, fn (string $name) => in_array($name, $notes, true)));
        $behind = $lastNote !== null
            ? (array_diff(array_slice($ran, $lastNote + 1), $notes) !== [] ? $ran[$lastNote] : null)
            : ($this->enquiryTouched($mode, $steps) ? ($notes[0] ?? null) : null);

        return new ToolCallTally(count($steps->countedCalls($mode->answerTool(), $this->decisions, $notes)), $behind);
    }

    /** Uspěl v tahu nástroj u poptávky ({@see OpensEnquiry})? */
    private function enquiryTouched(TurnMode $mode, TurnSteps $steps): bool
    {
        $tools = array_filter($this->tools->forMode($mode->mode()), fn (TurnTool $tool) => $tool instanceof OpensEnquiry);

        return array_filter($tools, fn (TurnTool $tool) => $steps->succeeded($tool->name())) !== [];
    }

    /**
     * Nástroje poznámek režimu ({@see NotesTool}).
     *
     * @return list<string>
     */
    private function notes(TurnMode $mode): array
    {
        return array_values(array_map(fn (TurnTool $tool) => $tool->name(), array_filter($this->tools->forMode($mode->mode()), fn (TurnTool $tool) => $tool instanceof NotesTool)));
    }

    private function decide(AssistantTurn $turn, TurnMode $mode, int $replySeq, int $index, ToolCall $call, int $callsInReply, TurnSteps $steps): GateVerdict
    {
        $answers = $call->name === $mode->answerTool();
        $refusal = $this->refusal($mode, $answers, $index, $callsInReply) ?? ($call->inputRejected ? self::UNSAFE_INPUT : null) ?? $this->repeatRefusal($mode, $call, $answers, $steps);
        $verdict = $refusal === null ? $this->gate->decide($call, $turn) : $this->gate->refuse($call, $refusal);
        $this->journal->recordVerdict($turn, $replySeq, $index, $call, $verdict);

        return $verdict;
    }

    /** Proč jádro volání nepustí (jedno volání na odpověď), nebo `null`. */
    private function refusal(TurnMode $mode, bool $answers, int $index, int $callsInReply): ?string
    {
        return ! $mode->parallelToolCalls() && ($index > 0 || ($answers && $callsInReply > 1)) ? self::ONE_PER_REPLY : null;
    }

    /**
     * Opakování téhož volání se stejným výsledkem ({@see RepeatedCallGuard}). Nehlídá se nástroj na odpověď (odpověď vrací
     * režim k přepsání sám) ani nástroj s vlastním počítadlem pokusů ({@see OwnAttemptLimit}): jeho přesnější strop a věta
     * pro model mají přednost. Odmítnuté opakování se počítá do rady jako každé odmítnuté volání ({@see TurnSteps::countedCalls()}).
     */
    private function repeatRefusal(TurnMode $mode, ToolCall $call, bool $answers, TurnSteps $steps): ?string
    {
        $limited = array_filter($this->tools->forMode($mode->mode()), fn (TurnTool $tool) => $tool instanceof OwnAttemptLimit && $tool->name() === $call->name);

        return $answers || $limited !== [] ? null : $this->repeats->refusal($steps, $call);
    }

    /**
     * Provede volání a k výsledku přiloží, co se Báře u něj vybavilo. Vybavené se uloží s krokem
     * jako odkazy; volání, které krok s výsledkem už má, nevybírá znovu a zopakuje totéž.
     *
     * @param  list<Recall>  $recalled  co se v tahu už vybavilo; nové se připíše
     * @param  bool  $resumed  verdikt je z kroku dřívějšího pokusu: volání pod svým klíčem už jednou běželo
     * @param  list<string>  $laterTools  nástroje dalších volání téže odpovědi ({@see ToolRun::$laterTools})
     * @return array{ToolOutcome, string|null} výsledek a blok paměti pro model
     */
    private function apply(AssistantTurn $turn, TurnMode $mode, int $replySeq, int $index, ToolCall $call, GateVerdict $verdict, TurnSteps $steps, array &$recalled, bool $resumed, array $laterTools): array
    {
        $started = hrtime(true);
        // Hranice čtení dřív, než volání cokoli přečte; obnovené volání ji nedostane (uložený výsledek akce je starší).
        $opened = $this->versions->open($resumed);
        $key = TurnKey::call($turn->id, $replySeq, $index);
        $actor = $this->actors->of($mode, $turn, $this->tools->find($call->name), $call)->under($verdict->ceiling);
        $run = new ToolRun($turn, $key, $actor, $laterTools);
        $writes = $this->writes->count();
        try {
            [$decided, $crashed] = [$this->decisions->get($verdict->decision)->apply($call, $run, $verdict), false];
        } catch (Throwable $e) {
            [$decided, $crashed] = [ToolCrash::outcome($e, mayHaveStored: $resumed || $this->writes->count() !== $writes), true];
        }
        $outcome = $this->notified($call, $run, $decided->pendingNotice, $mode->handOver($turn, $key, $decided));
        // Věta o čekajícím kroku s id karty jde jen k modelu a do paměti; otisk opakovaných volání se počítá bez ní (id je pokaždé jiné).
        $announced = $this->waitingStep->noted($outcome, $turn->companyId);

        if ($steps->hasResult($replySeq, $index)) {
            return [$announced, $this->memories->again($turn, $steps->recalledAt($replySeq, $index))];
        }
        // Před krokem s výsledkem: po pádu mezi nimi obnovený tah krok „zahodil“ i paměť nástrojů doplní (klíč z volání).
        $this->rejected->record($turn, $actor, $key, $call, $outcome);
        $this->directWrites->record($turn, $actor, $call, $outcome);
        $ran = $this->decisions->get($verdict->decision)->runsTool();
        $about = CompanyContext::run($turn->companyId, fn (): ?array => $this->versions->about($opened, $announced));
        // Spadlé volání nenese data, jen chybu na naší straně: další tah by z ní mylně vyčetl, že to nejde (#1713).
        if ($ran && ! $crashed) {
            $this->toolMemory->record($turn, $mode, $replySeq, $index, $call, $announced, $about);
        }
        [$new, $memory] = $this->memories->recall($turn, $outcome, $recalled) ?? [null, null];
        $this->journal->recordResult($turn, $replySeq, $index, $call, $outcome, (int) round((hrtime(true) - $started) / 1_000_000), $new, $ran ? Fingerprint::result($outcome) : null, $about['ids'] ?? []);

        if ($new !== null) {
            $recalled[] = $new;
        }

        return [$announced, $memory];
    }

    /**
     * Předaný výsledek `$outcome` s oznámením `$pending` založeným po předání; chyba předání (zpráva neodešla)
     * oznámení nezaloží. Rozhoduje jen to, jestli výsledek oznámení nese, ne nástroj ani režim.
     */
    private function notified(ToolCall $call, ToolRun $run, ?PendingNotice $pending, ToolOutcome $outcome): ToolOutcome
    {
        if ($pending === null || $outcome->isError) {
            return $outcome;
        }

        return $outcome->notified($this->notice->tell($call, $run, $pending->text(), PendingNotice::WHAT, $pending->subject, $pending->customerInputId));
    }

    private function result(AssistantTurn $turn, int $replySeq, int $index, ToolCall $call, ToolOutcome $outcome, ?string $memory): ToolResult
    {
        $result = new ToolResult($call->id, $outcome->text, $outcome->isError);
        $result = $outcome->advice === null ? $result : $result->withNote(ToolResult::CORE, $outcome->advice);
        $result = $memory === null ? $result : $result->withNote(ToolResult::RECALLED, $memory);
        // Pozorování výsledku v procesu, bez dalšího zápisu nebo volání modelu.
        Event::dispatch(ToolResult::class, [$result, $turn->id, $replySeq, $index]);

        return $result;
    }
}
