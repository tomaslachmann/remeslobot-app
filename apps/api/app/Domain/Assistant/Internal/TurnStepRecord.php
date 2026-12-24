<?php

namespace App\Domain\Assistant\Internal;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Řádek `assistant_turn_steps` (CONTEXT: Krok tahu). Technický log jako {@see TurnRecord}:
 * jen odkazy a rozhodnutí brány, žádné kopie vstupů a výstupů modelu (návrh §6.3).
 *
 * @property string $id
 * @property string $company_id
 * @property string $turn_id
 * @property int $seq
 * @property TurnStepKind $kind
 * @property int|null $reply_seq
 * @property int|null $tool_index
 * @property string|null $model_call_id
 * @property string|null $action_invocation_id
 * @property string|null $proposal_id
 * @property list<string>|null $presented_proposal_ids čekající karty, o kterých výsledek nástroje s řemeslníkem mluví (`ToolOutcome::$waitingCardId`, `$presentedCardIds`)
 * @property string|null $tool_name
 * @property string|null $tool_call_id
 * @property string|null $gate_decision
 * @property string|null $gate_reason
 * @property string|null $input_hash
 * @property string|null $result_hash
 * @property string|null $ceiling
 * @property string|null $ceiling_person_id
 * @property bool $ceiling_granted
 * @property string|null $pending_question
 * @property string|null $reached_tradesman
 * @property Recall|null $recalled
 * @property bool $is_error
 * @property string|null $failure druh neúspěchu chyby, kterou počítají pokusy nástroje (`AttemptFailure`, #1716)
 * @property int|null $latency_ms
 * @property CarbonImmutable $created_at
 *
 * @phpstan-import-type Recall from TouchedMemories
 */
final class TurnStepRecord extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $table = 'assistant_turn_steps';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'kind' => TurnStepKind::class,
            'seq' => 'integer',
            'reply_seq' => 'integer',
            'tool_index' => 'integer',
            'is_error' => 'boolean',
            'ceiling_granted' => 'boolean',
            'recalled' => 'array',
            'presented_proposal_ids' => 'array',
            'latency_ms' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }
}
