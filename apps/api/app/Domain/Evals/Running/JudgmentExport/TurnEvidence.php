<?php

namespace App\Domain\Evals\Running\JudgmentExport;

use App\Domain\Ai\Prompt;
use App\Domain\Assistant\Modes\Tradesman\Changes\ChangeSentenceWriter;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use stdClass;

/** Snímek firmy jednoho běhu. Do exportu nejdou surové bloky poskytovatele ani vstupy příkazů. */
final class TurnEvidence
{
    /** @return array<string, mixed> */
    public function of(string $companyId): array
    {
        return CompanyContext::run($companyId, function (): array {
            $turns = DB::table('assistant_turns')->orderBy('created_at')->orderBy('id')->get([
                'id', 'mode', 'submode', 'subject_type', 'trigger', 'state', 'after_input_id', 'last_input_id',
            ]);
            $steps = DB::table('assistant_turn_steps')->orderBy('turn_id')->orderBy('seq')->get([
                'turn_id', 'seq', 'kind', 'reply_seq', 'tool_index', 'tool_name', 'tool_call_id',
                'gate_decision', 'gate_reason', 'is_error', 'model_call_id', 'action_invocation_id', 'proposal_id',
            ]);
            $actions = DB::table('action_invocations')->whereIn('id', $steps->pluck('action_invocation_id')->filter())
                ->orderBy('created_at')->orderBy('id')->get(['id', 'command_type', 'actor_kind', 'outcome', 'result']);
            $calls = DB::table('model_calls')->whereIn('purpose', [Prompt::PURPOSE_TURN, ChangeSentenceWriter::PURPOSE])
                ->orderBy('created_at')->orderBy('id')->get(['id', 'purpose', 'request', 'response']);

            $contexts = $calls->map(self::context(...))->keyBy('model_call_id');
            $actions = $actions->map(function (stdClass $row): array {
                /** @var string|null $result */
                $result = $row->result;

                return [...(array) $row, 'result' => $result === null ? null : json_decode($result, flags: JSON_THROW_ON_ERROR)];
            })->keyBy('id');

            return [
                'turns' => $turns->map(fn (object $row) => (array) $row)->all(),
                'steps' => $steps->map(fn (object $row) => (array) $row)->all(),
                'actions' => $actions->values()->all(),
                'contexts' => $contexts->values()->all(),
                'terminal_tool_results' => self::terminalResults($steps->all(), $contexts->all()),
            ];
        });
    }

    /**
     * @param  array<int, stdClass>  $steps
     * @param  array<array-key, array<string, mixed>>  $contexts
     * @return list<array<string, mixed>>
     */
    private static function terminalResults(array $steps, array $contexts): array
    {
        $seen = [];
        $previousReply = [];
        foreach ($steps as $step) {
            /** @var string|null $callId */
            $callId = $step->model_call_id;
            if ($callId === null) {
                continue;
            }

            /** @var string $turnId */
            $turnId = $step->turn_id;
            $replySeq = $previousReply[$turnId] ?? null;
            if ($step->kind === 'model_reply') {
                /** @var int $seq */
                $seq = $step->seq;
                $previousReply[$turnId] = $seq;
            }
            if ($replySeq === null) {
                continue;
            }

            /** @var list<array{content: list<stdClass>}> $messages */
            $messages = $contexts[$callId]['messages'] ?? [];
            foreach ($messages as $message) {
                foreach ($message['content'] as $block) {
                    if ($block->kind === 'tool_result' && is_string($block->tool_call_id)) {
                        $seen[$turnId][$replySeq][$block->tool_call_id] = true;
                    }
                }
            }
        }

        $terminal = [];
        foreach ($steps as $step) {
            /** @var string $turnId */
            $turnId = $step->turn_id;
            /** @var string|null $toolId */
            $toolId = $step->tool_call_id;
            /** @var int|null $replySeq */
            $replySeq = $step->reply_seq;
            if ($step->kind === 'tool_result' && $toolId !== null && $replySeq !== null && ! isset($seen[$turnId][$replySeq][$toolId])) {
                /** @var array<string, mixed> $result */
                $result = (array) $step;
                $terminal[] = $result;
            }
        }

        return $terminal;
    }

    /** @return array<string, mixed> */
    private static function context(stdClass $call): array
    {
        /** @var string $json */
        $json = $call->request;
        /** @var object{format_version: int, system: string, stable_prefix: list<stdClass>, tools: list<stdClass>, messages: list<object{role: string, content: list<stdClass>}>} $request */
        $request = json_decode($json, flags: JSON_THROW_ON_ERROR);
        /** @var string|null $responseJson */
        $responseJson = $call->response;
        /** @var object{format_version: int, content: list<stdClass>, stop_reason: string, usage: stdClass}|null $response */
        $response = $responseJson === null ? null : json_decode($responseJson, flags: JSON_THROW_ON_ERROR);

        return [
            'model_call_id' => $call->id,
            'purpose' => $call->purpose,
            'format_version' => $request->format_version,
            'system' => $request->system,
            'stable_prefix' => $request->stable_prefix,
            'tools' => $request->tools,
            'messages' => array_map(fn (object $message) => [
                'role' => $message->role,
                'content' => array_values(array_filter($message->content, fn (stdClass $block) => in_array($block->kind ?? null, ['text', 'tool_call', 'tool_result'], true))),
            ], $request->messages),
            'response' => $response === null ? null : [
                ...(array) $response,
                'content' => array_values(array_filter($response->content, fn (stdClass $block) => in_array($block->kind ?? null, ['text', 'tool_call'], true))),
            ],
        ];
    }
}
