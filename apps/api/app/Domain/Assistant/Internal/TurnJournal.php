<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Jediný zapisovač tahů a jejich kroků (technický log, ADR 0035): každý zápis je krátká
 * transakce vlastním spojením `pgsql_log` za firmu tahu, mimo transakci volajícího, takže krok
 * zůstane i po pádu toho, co přišlo po něm. Čte hlavním spojením pod RLS.
 *
 * Krok je zapsaný dřív, než se podle něj jedná (odpověď modelu před prvním nástrojem, rozhodnutí
 * brány před provedením), takže obnovený tah ví, kde skončil. Do kroku nejdou kopie vstupů ani
 * výstupů, jen odkazy (návrh §6.3).
 */
final class TurnJournal
{
    /** Rozpracovaný tah subjektu (i po pádu workeru), nebo `null`. */
    public function running(string $companyId, string $subjectType, string $subjectId): ?AssistantTurn
    {
        return CompanyContext::run($companyId, fn () => TurnRecord::query()
            ->where(['subject_type' => $subjectType, 'subject_id' => $subjectId, 'state' => TurnState::Running])
            ->first()?->turn());
    }

    /** Běží tah režimu `$mode`, který se naposledy zapsal v posledních sekundách (čas databáze)? */
    public function runningSince(string $companyId, AssistantMode $mode, string $subjectType, string $subjectId, int $maxAgeSeconds): bool
    {
        return CompanyContext::run($companyId, fn () => TurnRecord::query()
            ->where(['mode' => $mode, 'subject_type' => $subjectType, 'subject_id' => $subjectId, 'state' => TurnState::Running])
            ->whereRaw('updated_at > now() - make_interval(secs => ?)', [$maxAgeSeconds])
            ->exists());
    }

    /**
     * Poslední vstup subjektu, který už vzal skončený tah režimu `$mode` (i neúspěšný: ten předal
     * vstupy řemeslníkovi návrhem předání); `null` = žádný. Kurzor je pro každý režim zvlášť:
     * vstupy jiného režimu (jiné kanály) nepřeskočí.
     */
    public function answeredUntil(string $companyId, AssistantMode $mode, string $subjectType, string $subjectId): ?string
    {
        return CompanyContext::run($companyId, fn () => TurnRecord::query()
            ->where(['mode' => $mode, 'subject_type' => $subjectType, 'subject_id' => $subjectId])
            ->where('state', '<>', TurnState::Running)
            ->whereNull('reopened_at')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->first()?->last_input_id);
    }

    /**
     * Tahy režimu `$mode`, které končily na `$inputIds`, přestanou platit jako odpověď: odpověď na
     * vstup neodešla a kurzor se vrátí před ně. Opakování nic nezmění.
     *
     * @param  list<string>  $inputIds
     */
    public function reopen(string $companyId, AssistantMode $mode, string $subjectType, string $subjectId, array $inputIds): void
    {
        $this->write($companyId, fn () => TurnRecord::on(Connections::LOG)
            ->where(['mode' => $mode, 'subject_type' => $subjectType, 'subject_id' => $subjectId])
            ->whereIn('last_input_id', $inputIds)->whereNull('reopened_at')
            ->update(['reopened_at' => now()]));
    }

    /** Tah přestane platit jako odpověď a jeho vstupy zase čekají (vrácení přiřazení, #692). */
    public function reopenTurn(AssistantTurn $turn): void
    {
        $this->write($turn->companyId, fn () => TurnRecord::on(Connections::LOG)
            ->whereKey($turn->id)->whereNull('reopened_at')
            ->update(['reopened_at' => now()]));
    }

    /** Přestal běžící tah platit (třeba ho vrácení přiřazení zastavilo)? */
    public function reopened(AssistantTurn $turn): bool
    {
        return CompanyContext::run($turn->companyId, fn () => TurnRecord::query()->whereKey($turn->id)->whereNotNull('reopened_at')->exists());
    }

    /**
     * Tahy subjektu založené nejpozději v `$before`, které vzaly některý ze vstupů `$inputIds`
     * (pozice vstupu leží v rozsahu tahu), od nejstaršího. I znovu otevřené: opakované zpracování
     * musí dojít ke stejnému výsledku.
     *
     * @param  list<string>  $inputIds
     * @return list<AssistantTurn>
     */
    public function coveringInputs(string $companyId, string $subjectType, string $subjectId, array $inputIds, CarbonImmutable $before): array
    {
        return $inputIds === [] ? [] : CompanyContext::run($companyId, fn () => array_values(TurnRecord::query()
            ->where(['subject_type' => $subjectType, 'subject_id' => $subjectId])
            ->where('created_at', '<=', $before->format('Y-m-d H:i:s.uP'))
            ->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('room_messages as input')->whereIn('input.id', $inputIds)
                ->whereRaw('(input.created_at, input.id) <= (select created_at, id from room_messages where id = assistant_turns.last_input_id)')
                ->whereRaw('(assistant_turns.after_input_id is null or (input.created_at, input.id) > (select created_at, id from room_messages where id = assistant_turns.after_input_id))'))
            ->orderBy('created_at')->orderBy('id')->get()->map(fn (TurnRecord $record) => $record->turn())->all()));
    }

    /**
     * Založí běžící tah. `null`, když na subjektu už jiný běží (nejvýš jeden, unikátní index).
     * `$trigger` je podnět tahu (`assistant_turns.trigger`): zpráva subjektu, nebo diktát.
     */
    public function start(string $companyId, AssistantMode $mode, string $subjectType, string $subjectId, ?string $afterInputId, string $lastInputId, string $agentVersion, string $trigger = 'message'): ?AssistantTurn
    {
        try {
            return $this->write($companyId, fn () => TurnRecord::on(Connections::LOG)->create([
                'company_id' => $companyId,
                'mode' => $mode,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'trigger' => $trigger,
                'after_input_id' => $afterInputId,
                'last_input_id' => $lastInputId,
                'agent_version' => $agentVersion,
                'state' => TurnState::Running,
            ])->refresh()->turn());
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /**
     * Job bere běžící tah (první běh i převzetí po pádu): zvýší počet pokusů a vrátí ho.
     * Tah, který mezitím skončil, nezmění a vrátí 0.
     */
    public function attempt(AssistantTurn $turn): int
    {
        $attempts = $this->write($turn->companyId, fn () => DB::connection(Connections::LOG)->scalar(
            'update assistant_turns set attempts = attempts + 1, updated_at = now() where id = ? and state = ? returning attempts',
            [$turn->id, TurnState::Running->value],
        ));

        return is_int($attempts) ? $attempts : 0;
    }

    /** Kolikrát tah zatím vzal job. */
    public function attempts(AssistantTurn $turn): int
    {
        $attempts = CompanyContext::run($turn->companyId, fn () => TurnRecord::query()->whereKey($turn->id)->value('attempts'));

        return is_int($attempts) ? $attempts : 0;
    }

    public function steps(AssistantTurn $turn): TurnSteps
    {
        return new TurnSteps(CompanyContext::run($turn->companyId, fn () => array_values(
            TurnStepRecord::query()->where('turn_id', $turn->id)->orderBy('seq')->get()->all(),
        )));
    }

    /**
     * Odpověď modelu s id záznamu volání a v téže transakci model a útrata volání do součtů
     * tahu. Vrátí `seq` kroku: „krok“ v klíči idempotence nástrojů.
     */
    public function recordReply(AssistantTurn $turn, string $modelCallId): int
    {
        return $this->write($turn->companyId, function () use ($turn, $modelCallId): int {
            $seq = $this->append($turn, TurnStepKind::ModelReply, ['model_call_id' => $modelCallId]);
            $this->addCost($turn, $modelCallId);

            return $seq;
        });
    }

    /** Zaznamená i selhaný pokus; nikdy se neobnovuje jako odpověď modelu. */
    public function recordFailure(AssistantTurn $turn, string $modelCallId): void
    {
        $this->write($turn->companyId, function () use ($turn, $modelCallId): void {
            $this->append($turn, TurnStepKind::ModelFailure, ['model_call_id' => $modelCallId]);
            $this->addCost($turn, $modelCallId);
        });
    }

    private function addCost(AssistantTurn $turn, string $modelCallId): void
    {
        DB::connection(Connections::LOG)->update(<<<'SQL'
                update assistant_turns t
                set model = c.model,
                    input_tokens = t.input_tokens + c.input_tokens,
                    output_tokens = t.output_tokens + c.output_tokens,
                    cost_microusd = t.cost_microusd + coalesce(c.cost_microusd, 0),
                    updated_at = now()
                from model_calls c
                where t.id = ? and c.id = ?
                SQL, [$turn->id, $modelCallId]);
    }

    public function recordVerdict(AssistantTurn $turn, int $replySeq, int $index, ToolCall $call, GateVerdict $verdict): void
    {
        $this->append($turn, TurnStepKind::GateDecision, [
            ...$this->call($replySeq, $index, $call),
            'gate_decision' => $verdict->decision,
            'gate_reason' => $verdict->reason,
            'ceiling' => $verdict->ceiling->limit->value,
            'ceiling_person_id' => $verdict->ceiling->personId,
            'ceiling_granted' => $verdict->ceiling->granted,
        ]);
    }

    public function recordResult(AssistantTurn $turn, int $replySeq, int $index, ToolCall $call, ToolOutcome $outcome, int $latencyMs): void
    {
        $this->append($turn, TurnStepKind::ToolResult, [
            ...$this->call($replySeq, $index, $call),
            'action_invocation_id' => $outcome->actionInvocationId,
            'proposal_id' => $outcome->proposalId,
            'pending_question' => $outcome->pendingQuestion,
            'is_error' => $outcome->isError,
            'latency_ms' => $latencyMs,
        ]);
    }

    /** Položka okna diktátu, kterou tah zahodil: klíč slotu a důvod (metrika evalu). */
    public function recordDiscard(AssistantTurn $turn, string $slot, string $reason): void
    {
        $this->append($turn, TurnStepKind::Discard, ['slot' => $slot, 'discard_reason' => $reason]);
    }

    public function recordProposal(AssistantTurn $turn, string $proposalId): void
    {
        $this->append($turn, TurnStepKind::Proposal, ['proposal_id' => $proposalId]);
    }

    /** Ukončí běžící tah; tah, který už neběží, nezmění. */
    public function finish(AssistantTurn $turn, TurnState $state, ?string $error = null): void
    {
        $this->write($turn->companyId, fn () => TurnRecord::on(Connections::LOG)
            ->whereKey($turn->id)
            ->where('state', TurnState::Running)
            ->update(['state' => $state, 'error' => $error, 'updated_at' => DB::raw('now()')]));
    }

    /**
     * @param  array<string, mixed>  $columns
     */
    private function append(AssistantTurn $turn, TurnStepKind $kind, array $columns): int
    {
        return $this->write($turn->companyId, function () use ($turn, $kind, $columns): int {
            $last = TurnStepRecord::on(Connections::LOG)->where('turn_id', $turn->id)->orderByDesc('seq')->first();
            $seq = ($last === null ? 0 : $last->seq) + 1;
            TurnStepRecord::on(Connections::LOG)->create(['company_id' => $turn->companyId, 'turn_id' => $turn->id, 'seq' => $seq, 'kind' => $kind, ...$columns]);

            return $seq;
        });
    }

    /**
     * @return array{reply_seq: int, tool_index: int, tool_name: string, tool_call_id: string}
     */
    private function call(int $replySeq, int $index, ToolCall $call): array
    {
        return ['reply_seq' => $replySeq, 'tool_index' => $index, 'tool_name' => $call->name, 'tool_call_id' => $call->id];
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     *
     * @param-immediately-invoked-callable $write
     */
    private function write(string $companyId, Closure $write): mixed
    {
        return CompanyContext::run($companyId, $write, Connections::LOG);
    }
}
