<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Ai\SchemaValidator;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\Gate\ToolGate;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Proposals\TurnKey;

/**
 * Volání nástrojů jedné odpovědi modelu (návrh §1.3, H3): každé projde bránou, rozhodnutí se
 * uloží jako krok dřív, než se podle něj jedná, a provede ho modul rozhodnutí s klíčem
 * `turn:{turn_id}:{krok}:{index}`. Po obnově se rozhodnutí bere z kroku (brána znovu
 * nerozhoduje) a volání se provede znovu se stejným klíčem: čtecí nástroj čte aktuální stav,
 * zápisový dostane uložený výsledek z `Actions::run`. Chybějící krok `tool_result` se doplní.
 *
 * Strop volání režimu platí i uvnitř odpovědi (návrh §1.7: odpověď se vždy ověří lokálně):
 * volání nad zbývající rozpočet a v režimu bez paralelních volání každé další volání téže
 * odpovědi brána odmítne. Model dostane výsledek ke každému volání, jen se neprovede.
 *
 * Vstup nástroje, který není strict, ověří tady validátor portu ({@see SchemaValidator}; strict
 * vstup ověřil port už v odpovědi): neplatný vstup se neprovede ani nenavrhne, model dostane
 * porušení jako chybu nástroje a může volání opravit (#345, návrh §1.7).
 */
final readonly class ToolCalls
{
    public const string OVER_LIMIT = 'Strop volání nástrojů tahu je vyčerpaný. Odpověz bez dalších nástrojů.';

    public const string ONE_PER_REPLY = 'Na jednu odpověď smíš volat jen jeden nástroj. Další zavolej v příští odpovědi.';

    public const string INVALID_INPUT = 'Vstup nástroje neodpovídá schématu, nic se neprovedlo. Oprav ho a zavolej nástroj znovu:';

    public function __construct(
        private ToolGate $gate,
        private TurnTools $tools,
        private GateDecisions $decisions,
        private TurnJournal $journal,
    ) {}

    /**
     * @param  list<ToolCall>  $calls  volání odpovědi uložené jako krok `$replySeq`, v jejím pořadí
     * @return list<ToolResult>
     */
    public function run(AssistantTurn $turn, TurnMode $mode, int $replySeq, array $calls, TurnSteps $steps): array
    {
        $budget = $mode->toolCallLimit() - $steps->toolCallsBefore($replySeq);
        $results = [];

        foreach ($calls as $index => $call) {
            $verdict = $steps->verdict($replySeq, $index) ?? $this->decide($turn, $mode, $replySeq, $index, $call, $budget);
            $results[] = $this->apply($turn, $mode, $replySeq, $index, $call, $verdict, $steps);
        }

        return $results;
    }

    private function decide(AssistantTurn $turn, TurnMode $mode, int $replySeq, int $index, ToolCall $call, int $budget): GateVerdict
    {
        $refusal = $this->refusal($mode, $index, $budget) ?? $this->invalidInput($call);
        $verdict = $refusal === null ? $this->gate->decide($call, $turn) : $this->gate->refuse($call, $refusal);
        $this->journal->recordVerdict($turn, $replySeq, $index, $call, $verdict);

        return $verdict;
    }

    /** Proč jádro volání nepustí (strop, jedno volání na odpověď), nebo `null`. */
    private function refusal(TurnMode $mode, int $index, int $budget): ?string
    {
        if ($index >= $budget) {
            return self::OVER_LIMIT;
        }

        return $index > 0 && ! $mode->parallelToolCalls() ? self::ONE_PER_REPLY : null;
    }

    /** Porušení schématu ve vstupu nestrict nástroje jako důvod pro model, nebo `null`. */
    private function invalidInput(ToolCall $call): ?string
    {
        $definition = $this->tools->find($call->name)?->definition();
        $violations = $definition === null || $definition->strict ? [] : SchemaValidator::violations($definition->parametersSchema, $call->inputJson);

        return $violations === [] ? null : self::INVALID_INPUT.' '.implode('; ', $violations);
    }

    private function apply(AssistantTurn $turn, TurnMode $mode, int $replySeq, int $index, ToolCall $call, GateVerdict $verdict, TurnSteps $steps): ToolResult
    {
        $started = hrtime(true);
        $outcome = $this->decisions->get($verdict->decision)
            ->apply($call, new ToolRun($turn, TurnKey::call($turn->id, $replySeq, $index), $mode->actor($turn)->under($verdict->ceiling)), $verdict);

        if (! $steps->hasResult($replySeq, $index)) {
            $this->journal->recordResult($turn, $replySeq, $index, $call, $outcome, (int) round((hrtime(true) - $started) / 1_000_000));
        }

        return new ToolResult($call->id, $outcome->text, $outcome->isError);
    }
}
