<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\ToolCallTally;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\Gate\ToolGate;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\RepeatedCalls\Fingerprint;
use App\Domain\Assistant\RepeatedCalls\RepeatedCallGuard;
use App\Domain\Assistant\StepLog\RejectedCallSteps;
use App\Domain\Assistant\Tools\NotesTool;
use App\Domain\Assistant\Tools\OpensEnquiry;
use App\Domain\Assistant\Tools\OwnAttemptLimit;
use App\Domain\Assistant\Tools\PendingNotice;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnNotice;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Proposals\TurnKey;
use App\Support\Database\NulInJsonb;
use Illuminate\Support\Facades\Event;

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
 * Příkaz, který `Actions::run` odmítl, je v deníku krok „zahodil“ ({@see RejectedCallSteps}).
 *
 * Strop volání režimu platí i uvnitř odpovědi (návrh §1.7: odpověď se vždy ověří lokálně):
 * volání nad zbývající rozpočet a v režimu bez paralelních volání každé další volání téže
 * odpovědi brána odmítne. Model dostane výsledek ke každému volání, jen se neprovede. Nástroj na
 * odpověď ({@see TurnMode::answerTool()}) se po provedení do stropu nepočítá a strop ho nezastaví. Provedené
 * poznámky ({@see NotesTool}) taky ne: mají vlastní pojistku se stejným stropem ({@see self::NOTES_OVER_LIMIT}). V režimu
 * bez paralelních volání nejde ani s dalším voláním v téže odpovědi: tah by jím skončil a volání za ním
 * by se tiše ztratilo. Odpověď na prvním místě se proto odmítne i s voláním za ní a model je zopakuje po
 * jednom; za jiným voláním se odmítne jen ona.
 *
 * Třetí stejné volání téhož nástroje se stejným vstupem a výsledkem brána odmítne ({@see RepeatedCallGuard}, #1275).
 *
 * @phpstan-import-type Recall from TouchedMemories
 */
final readonly class ToolCalls
{
    public const string OVER_LIMIT = 'Strop volání nástrojů tahu je vyčerpaný. Odpověz bez dalších nástrojů.';

    public const string NOTES_OVER_LIMIT = 'Zápis už v tomto tahu přepisuješ moc často. Dokonči tah bez dalšího zápisu.';

    public const string ONE_PER_REPLY = 'Na jednu odpověď smíš volat jen jeden nástroj. Další zavolej v příští odpovědi.';

    public const string UNSAFE_INPUT = NulInJsonb::REASON.' Oprav vstup a zavolej nástroj znovu.';

    public function __construct(
        private ToolGate $gate,
        private GateDecisions $decisions,
        private ToolStepJournal $journal,
        private TouchedMemories $memories,
        private RejectedCallSteps $rejected,
        private TurnTools $tools,
        private RepeatedCallGuard $repeats,
        private TurnNotice $notice,
    ) {}

    /**
     * @param  list<ToolCall>  $calls  volání odpovědi uložené jako krok `$replySeq`, v jejím pořadí
     * @return array{list<ToolResult>, bool} výsledky a jestli některé volání tah ukončilo ({@see ToolOutcome::$endsTurn})
     */
    public function run(AssistantTurn $turn, TurnMode $mode, int $replySeq, array $calls, TurnSteps $steps): array
    {
        $notes = $this->notes($mode);
        $work = $this->countedBefore($steps, $mode, $replySeq, $notes);
        // Zbývá do stropu: pracovní volání a provedené poznámky, každé zvlášť se stropem režimu.
        $left = ['work' => $mode->toolCallLimit() - $work, 'notes' => $mode->toolCallLimit() - ($this->countedBefore($steps, $mode, $replySeq, []) - $work)];
        $results = [];
        $endsTurn = false;
        $recalled = $steps->recalled();

        foreach ($calls as $index => $call) {
            $kind = in_array($call->name, $notes, true) ? 'notes' : 'work';
            $over = $left[$kind]-- <= 0;
            $verdict = $steps->verdict($replySeq, $index) ?? $this->decide($turn, $mode, $replySeq, $index, $call, $over ? $kind : null, count($calls), $steps);
            [$outcome, $memory] = $this->apply($turn, $mode, $replySeq, $index, $call, $verdict, $steps, $recalled);
            $results[] = $this->result($turn, $replySeq, $index, $call, $outcome, $memory);
            $endsTurn = $endsTurn || $outcome->endsTurn;
        }

        return [$results, $endsTurn];
    }

    /**
     * Počítaná volání z odpovědí před odpovědí `$replySeq`, bez provedených volání nástrojů `$uncounted`.
     *
     * @param  list<string>  $uncounted
     */
    private function countedBefore(TurnSteps $steps, TurnMode $mode, int $replySeq, array $uncounted): int
    {
        $counted = $steps->countedCalls($mode->answerTool(), $this->decisions, $uncounted);

        return count(array_filter($counted, fn (TurnStepRecord $step) => $step->reply_seq < $replySeq));
    }

    /**
     * Kolik volání nástrojů se tahu počítá do rady a stropu ({@see TurnSteps::countedCalls()}), kolik bylo provedených
     * poznámek ({@see NotesTool}) a jestli poznámky zaostaly za tahem. Provedené poznámky pracovní rozpočet neberou;
     * proti zacyklení mají vlastní pojistku. Pořadí se pozná z kroků tahu, ne z textu.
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

        $work = count($steps->countedCalls($mode->answerTool(), $this->decisions, $notes));

        return new ToolCallTally($work, count($counted) - $work, $behind);
    }

    /** Uspěl v tahu nástroj u poptávky ({@see OpensEnquiry})? */
    private function enquiryTouched(TurnMode $mode, TurnSteps $steps): bool
    {
        $tools = array_filter($this->tools->forMode($mode->mode()), fn (TurnTool $tool) => $tool instanceof OpensEnquiry);

        return array_filter($tools, fn (TurnTool $tool) => $steps->succeeded($tool->name())) !== [];
    }

    /**
     * Došel strop? Po stropu se model už nevolá. Režim s nástrojem na odpověď ({@see TurnMode::answerTool()})
     * ho po stropu zavolá, aby na odpověď zbylo místo: strop tam došel až voláním jiného nástroje nad
     * něj, které brána odmítla. Rozhoduje, jestli režim nástroj má, ne jaký režim to je.
     */
    public function exhausted(TurnMode $mode, int $calls): bool
    {
        return $mode->answerTool() === null ? $calls >= $mode->toolCallLimit() : $calls > $mode->toolCallLimit();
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

    /** @param  'work'|'notes'|null  $over  který strop volání přetáhlo, nebo `null` */
    private function decide(AssistantTurn $turn, TurnMode $mode, int $replySeq, int $index, ToolCall $call, ?string $over, int $callsInReply, TurnSteps $steps): GateVerdict
    {
        $answers = $call->name === $mode->answerTool();
        $refusal = $this->refusal($mode, $answers, $index, $over, $callsInReply) ?? ($call->inputRejected ? self::UNSAFE_INPUT : null) ?? $this->repeatRefusal($mode, $call, $answers, $steps);
        $verdict = $refusal === null ? $this->gate->decide($call, $turn) : $this->gate->refuse($call, $refusal);
        $this->journal->recordVerdict($turn, $replySeq, $index, $call, $verdict);

        return $verdict;
    }

    /** Proč jádro volání nepustí (strop, jedno volání na odpověď), nebo `null`. */
    private function refusal(TurnMode $mode, bool $answers, int $index, ?string $over, int $callsInReply): ?string
    {
        if ($over !== null && ! $answers) {
            return $over === 'notes' ? self::NOTES_OVER_LIMIT : self::OVER_LIMIT;
        }

        return ! $mode->parallelToolCalls() && ($index > 0 || ($answers && $callsInReply > 1)) ? self::ONE_PER_REPLY : null;
    }

    /**
     * Opakování téhož volání se stejným výsledkem ({@see RepeatedCallGuard}). Nehlídá se nástroj na odpověď (odpověď vrací
     * režim k přepsání sám) ani nástroj s vlastním počítadlem pokusů ({@see OwnAttemptLimit}): jeho přesnější strop a věta
     * pro model mají přednost. Strop volání režimu se ale vyhodnotí dřív a odmítnuté opakování bere místo ve stropu
     * jako každé odmítnuté volání ({@see TurnSteps::countedCalls()}).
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
     * @return array{ToolOutcome, string|null} výsledek a blok paměti pro model
     */
    private function apply(AssistantTurn $turn, TurnMode $mode, int $replySeq, int $index, ToolCall $call, GateVerdict $verdict, TurnSteps $steps, array &$recalled): array
    {
        $started = hrtime(true);
        $key = TurnKey::call($turn->id, $replySeq, $index);
        $actor = $mode->actor($turn)->under($verdict->ceiling);
        $run = new ToolRun($turn, $key, $actor);
        $decided = $this->decisions->get($verdict->decision)->apply($call, $run, $verdict);
        $outcome = $this->notified($call, $run, $decided->pendingNotice, $mode->handOver($turn, $key, $decided));

        if ($steps->hasResult($replySeq, $index)) {
            return [$outcome, $this->memories->again($turn, $steps->recalledAt($replySeq, $index))];
        }
        // Před krokem s výsledkem: po pádu mezi nimi obnovený tah krok „zahodil“ doplní (klíč z volání).
        $this->rejected->record($turn, $actor, $key, $call, $outcome);
        [$new, $memory] = $this->memories->recall($turn, $outcome, $recalled) ?? [null, null];
        $this->journal->recordResult($turn, $replySeq, $index, $call, $outcome, (int) round((hrtime(true) - $started) / 1_000_000), $new, $this->decisions->get($verdict->decision)->runsTool() ? Fingerprint::result($outcome) : null);

        if ($new !== null) {
            $recalled[] = $new;
        }

        return [$outcome, $memory];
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

        return $outcome->notified($this->notice->tell($call, $run, $pending->text, PendingNotice::WHAT, $pending->subject));
    }

    private function result(AssistantTurn $turn, int $replySeq, int $index, ToolCall $call, ToolOutcome $outcome, ?string $memory): ToolResult
    {
        $result = new ToolResult($call->id, $memory === null ? $outcome->text : "{$outcome->text}\n\n{$memory}", $outcome->isError);
        // Pozorování výsledku v procesu, bez dalšího zápisu nebo volání modelu.
        Event::dispatch(ToolResult::class, [$result, $turn->id, $replySeq, $index]);

        return $result;
    }
}
