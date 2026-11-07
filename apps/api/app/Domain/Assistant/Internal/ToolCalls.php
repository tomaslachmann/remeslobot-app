<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\Gate\ToolGate;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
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
 *
 * Strop volání režimu platí i uvnitř odpovědi (návrh §1.7: odpověď se vždy ověří lokálně):
 * volání nad zbývající rozpočet a v režimu bez paralelních volání každé další volání téže
 * odpovědi brána odmítne. Model dostane výsledek ke každému volání, jen se neprovede. Nástroj na
 * odpověď ({@see TurnMode::answerTool()}) se po provedení do stropu nepočítá a strop ho nezastaví. V režimu
 * bez paralelních volání nejde ani s dalším voláním v téže odpovědi: tah by jím skončil a volání za ním
 * by se tiše ztratilo. Odpověď na prvním místě se proto odmítne i s voláním za ní a model je zopakuje po
 * jednom; za jiným voláním se odmítne jen ona.
 */
final readonly class ToolCalls
{
    public const string OVER_LIMIT = 'Strop volání nástrojů tahu je vyčerpaný. Odpověz bez dalších nástrojů.';

    public const string ONE_PER_REPLY = 'Na jednu odpověď smíš volat jen jeden nástroj. Další zavolej v příští odpovědi.';

    public const string UNSAFE_INPUT = NulInJsonb::REASON.' Oprav vstup a zavolej nástroj znovu.';

    public function __construct(
        private ToolGate $gate,
        private GateDecisions $decisions,
        private TurnJournal $journal,
    ) {}

    /**
     * @param  list<ToolCall>  $calls  volání odpovědi uložené jako krok `$replySeq`, v jejím pořadí
     * @return array{list<ToolResult>, bool} výsledky a jestli některé volání tah ukončilo ({@see ToolOutcome::$endsTurn})
     */
    public function run(AssistantTurn $turn, TurnMode $mode, int $replySeq, array $calls, TurnSteps $steps): array
    {
        $budget = $mode->toolCallLimit() - $steps->toolCallsBefore($replySeq, $mode->answerTool(), $this->decisions);
        $results = [];
        $endsTurn = false;

        foreach ($calls as $index => $call) {
            $verdict = $steps->verdict($replySeq, $index) ?? $this->decide($turn, $mode, $replySeq, $index, $call, $budget, count($calls));
            $outcome = $this->apply($turn, $mode, $replySeq, $index, $call, $verdict, $steps);
            $results[] = $this->result($turn, $replySeq, $index, $call, $outcome);
            $endsTurn = $endsTurn || $outcome->endsTurn;
        }

        return [$results, $endsTurn];
    }

    /** Kolik volání nástrojů se tahu počítá do stropu ({@see TurnSteps::toolCalls()}). */
    public function counted(TurnMode $mode, TurnSteps $steps): int
    {
        return $steps->toolCalls($mode->answerTool(), $this->decisions);
    }

    private function decide(AssistantTurn $turn, TurnMode $mode, int $replySeq, int $index, ToolCall $call, int $budget, int $callsInReply): GateVerdict
    {
        $refusal = $this->refusal($mode, $call, $index, $budget, $callsInReply) ?? ($call->inputRejected ? self::UNSAFE_INPUT : null);
        $verdict = $refusal === null ? $this->gate->decide($call, $turn) : $this->gate->refuse($call, $refusal);
        $this->journal->recordVerdict($turn, $replySeq, $index, $call, $verdict);

        return $verdict;
    }

    /** Proč jádro volání nepustí (strop, jedno volání na odpověď), nebo `null`. */
    private function refusal(TurnMode $mode, ToolCall $call, int $index, int $budget, int $callsInReply): ?string
    {
        $answers = $call->name === $mode->answerTool();

        if ($index >= $budget && ! $answers) {
            return self::OVER_LIMIT;
        }

        return ! $mode->parallelToolCalls() && ($index > 0 || ($answers && $callsInReply > 1)) ? self::ONE_PER_REPLY : null;
    }

    private function apply(AssistantTurn $turn, TurnMode $mode, int $replySeq, int $index, ToolCall $call, GateVerdict $verdict, TurnSteps $steps): ToolOutcome
    {
        $started = hrtime(true);
        $key = TurnKey::call($turn->id, $replySeq, $index);
        $outcome = $this->decisions->get($verdict->decision)->apply($call, new ToolRun($turn, $key, $mode->actor($turn)->under($verdict->ceiling)), $verdict);
        $outcome = $mode->handOver($turn, $key, $outcome);

        if (! $steps->hasResult($replySeq, $index)) {
            $this->journal->recordResult($turn, $replySeq, $index, $call, $outcome, (int) round((hrtime(true) - $started) / 1_000_000));
        }

        return $outcome;
    }

    private function result(AssistantTurn $turn, int $replySeq, int $index, ToolCall $call, ToolOutcome $outcome): ToolResult
    {
        $result = new ToolResult($call->id, $outcome->text, $outcome->isError);
        // Pozorování výsledku v procesu, bez dalšího zápisu nebo volání modelu.
        Event::dispatch(ToolResult::class, [$result, $turn->id, $replySeq, $index]);

        return $result;
    }
}
