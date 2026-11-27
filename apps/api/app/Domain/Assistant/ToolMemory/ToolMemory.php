<?php

namespace App\Domain\Assistant\ToolMemory;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\TurnContext;
use App\Domain\Assistant\Internal\ToolCalls;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Paměť nástrojů (CONTEXT: Paměť nástrojů, #1660, rodič #1492): co nástroje vrátily v dřívějších tazích, dostane Bára
 * v dalším tahu jako data pod historií. Funguje pro každý nástroj bez práce na něm a jádro se podle režimu ani
 * nástroje nevětví: paměť má jen režim s rozhraním {@see RemembersToolResults}, délku říká jeho zásada.
 *
 * Zápis ({@see record()}) volá {@see ToolCalls} u volání, které brána pustila, před krokem s výsledkem; ukládá
 * čistý text výsledku (bez vybavené paměti a připomínek tahu), i chybu, která nese data. Nástroj na odpověď režimu
 * se neukládá, odpověď je v historii. Čtení ({@see for()}) volá {@see TurnContext} za popisem subjektu (vrstva 5,
 * za poslední hranicí cache). Tvrdá pravidla jsou tady, ne v zásadě: stejná firma (RLS), subjekt, režim a zákazník
 * tahu, jen tahy založené před začátkem tohoto tahu. Obnovený tah kontext neskládá znovu, paměť se mu nezmění.
 */
final readonly class ToolMemory
{
    /**
     * Uloží výsledek volání, které brána pustila. Zápis je idempotentní (unikát tahu, odpovědi a pořadí), obnovený
     * tah řádek nezdvojí. Selhání zápisu tah nezastaví: paměť je pomůcka, pravdu drží kód při zápisu.
     */
    public function record(AssistantTurn $turn, TurnMode $mode, int $replySeq, int $index, ToolCall $call, ToolOutcome $outcome): void
    {
        if (! $mode instanceof RemembersToolResults || $call->name === $mode->answerTool()) {
            return;
        }

        try {
            CompanyContext::run($turn->companyId, fn () => DB::connection(Connections::LOG)->table('assistant_tool_records')->insertOrIgnore([
                'id' => (string) Str::uuid7(),
                'company_id' => $turn->companyId,
                'turn_id' => $turn->id,
                'subject_type' => $turn->subjectType,
                'subject_id' => $turn->subjectId,
                'mode' => $turn->mode->value,
                'scope_person_id' => $mode->scope($turn)->person(null),
                'reply_seq' => $replySeq,
                'tool_index' => $index,
                'tool_name' => $call->name,
                'input' => json_encode((object) $call->input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'result' => $outcome->text,
                'is_error' => $outcome->isError,
                // TODO(#1663): výsledek, který se nepřehrává (součty, podezření z karantény), řekne nástroj.
                'replay' => ToolRecord::REPLAY_FULL,
                'created_at' => CarbonImmutable::now(),
            ]), Connections::LOG);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Blok paměti pro tah `$turn` ({@see ToolMemoryBlock}), nebo `null`, když režim paměť nemá nebo není co přehrát.
     * Čte ve firmě tahu z `CompanyContext::run()` volajícího.
     */
    public function for(AssistantTurn $turn, TurnMode $mode): ?string
    {
        if (! $mode instanceof RemembersToolResults) {
            return null;
        }
        $policy = $mode->toolMemory();
        $turns = DB::table('assistant_turns')
            ->where('subject_type', $turn->subjectType)
            ->where('subject_id', $turn->subjectId)
            ->where('mode', $turn->mode->value)
            ->where('id', '<>', $turn->id)
            ->where('created_at', '<', $turn->startedAt)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit($policy->turns)
            ->pluck('id')->all();

        if ($turns === []) {
            return null;
        }
        $records = ToolRecord::query()
            ->select('assistant_tool_records.*')
            ->join('assistant_turns as t', 't.id', '=', 'assistant_tool_records.turn_id')
            ->whereIn('assistant_tool_records.turn_id', $turns)
            ->where('assistant_tool_records.subject_type', $turn->subjectType)
            ->where('assistant_tool_records.subject_id', $turn->subjectId)
            ->where('assistant_tool_records.mode', $turn->mode->value)
            ->whereRaw('assistant_tool_records.scope_person_id is not distinct from ?', [$mode->scope($turn)->person(null)])
            ->where('assistant_tool_records.created_at', '>=', $turn->startedAt->subHours($policy->maxAgeHours))
            ->orderBy('t.created_at')->orderBy('t.id')->orderBy('reply_seq')->orderBy('tool_index')
            ->get()->all();

        return ToolMemoryBlock::of(array_values($records), $policy, TurnClock::timezone());
    }
}
