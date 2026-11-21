<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\FallbackReason;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Řádek `assistant_turns`. Technický log, ne doménový model (ADR 0035): nepoužívá
 * `BelongsToCompany`, zapisuje ho jen {@see TurnJournal} spojením `pgsql_log` a čte se hlavním
 * spojením pod RLS v `CompanyContext::run()`.
 *
 * @property string $id
 * @property string $company_id
 * @property AssistantMode $mode
 * @property string|null $submode
 * @property string $subject_type
 * @property string $subject_id
 * @property string $trigger
 * @property string|null $after_input_id
 * @property string|null $last_input_id prázdné jen u tahu z podnětů (`trigger = event`, CHECK)
 * @property string $agent_version
 * @property string|null $model
 * @property int $input_tokens
 * @property int $output_tokens
 * @property int $cost_microusd
 * @property TurnState $state
 * @property int $attempts
 * @property string|null $error
 * @property FallbackReason|null $fallback_reason důvod zálohy, kterou tah skončil ve smyčce (#1273)
 * @property CarbonImmutable|null $reopened_at odpověď tahu se zastavila, jeho vstupy zase čekají na odpověď
 * @property CarbonImmutable|null $cancelled_at řemeslník vstup tahu zrušil: model se už nevolá, odpověď se neuloží
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
final class TurnRecord extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $table = 'assistant_turns';

    protected $guarded = [];

    /** Čas s mikrosekundami: tahy subjektu se řadí podle (`created_at`, `id`). */
    protected $dateFormat = 'Y-m-d H:i:s.uO';

    public function turn(): AssistantTurn
    {
        return new AssistantTurn(
            $this->id,
            $this->company_id,
            $this->mode,
            $this->subject_type,
            $this->subject_id,
            $this->after_input_id,
            $this->last_input_id,
            $this->agent_version,
            $this->created_at,
            $this->trigger,
        );
    }

    protected function casts(): array
    {
        return [
            'mode' => AssistantMode::class,
            'state' => TurnState::class,
            'fallback_reason' => FallbackReason::class,
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'cost_microusd' => 'integer',
            'attempts' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'reopened_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
    }
}
