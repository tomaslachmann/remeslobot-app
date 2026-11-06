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
                ->orderBy('created_at')->orderBy('id')->get(['id', 'command_type', 'actor_kind', 'outcome']);
            $calls = DB::table('model_calls')->whereIn('purpose', [Prompt::PURPOSE_TURN, ChangeSentenceWriter::PURPOSE])
                ->orderBy('created_at')->orderBy('id')->get(['id', 'purpose', 'request']);

            return [
                'turns' => $turns->map(fn (object $row) => (array) $row)->all(),
                'steps' => $steps->map(fn (object $row) => (array) $row)->all(),
                'actions' => $actions->map(fn (object $row) => (array) $row)->all(),
                'contexts' => $calls->map(self::context(...))->all(),
            ];
        });
    }

    /** @return array<string, mixed> */
    private static function context(stdClass $call): array
    {
        /** @var string $json */
        $json = $call->request;
        /** @var object{format_version: int, messages: list<object{role: string, content: list<stdClass>}>} $request */
        $request = json_decode($json, flags: JSON_THROW_ON_ERROR);

        return [
            'model_call_id' => $call->id,
            'purpose' => $call->purpose,
            'format_version' => $request->format_version,
            'messages' => array_map(fn (object $message) => [
                'role' => $message->role,
                'content' => array_values(array_filter($message->content, fn (stdClass $block) => in_array($block->kind ?? null, ['text', 'tool_call', 'tool_result'], true))),
            ], $request->messages),
        ];
    }
}
