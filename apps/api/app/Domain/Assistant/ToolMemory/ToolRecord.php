<?php

namespace App\Domain\Assistant\ToolMemory;

use App\Domain\Assistant\PersonErasure\EraseTurnLog;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * Řádek `assistant_tool_records` (CONTEXT: Paměť nástrojů, #1660): vstup a čistý text výsledku jednoho volání
 * nástroje. Technický log jako `assistant_turn_steps` (ADR 0035): zapisuje ho {@see ToolMemory} spojením logu,
 * čte se v `CompanyContext::run()` pod RLS. Obsahuje osobní údaje, proto retence 14 dní (`retain_until` dává
 * databáze, ADR 0040); prošlé řádky maže každou hodinu `model:prune` pod retenční rolí.
 *
 * Kopie osobních údajů bez vazby na člověka, proto se maže plošně za firmu ({@see ToolMemoryErasure}) pod retenční
 * rolí (aplikace mazat nesmí): při „zapomeň“ (`forget_memory`, #1663) a při výmazu kohokoli ve firmě.
 * Výmaz člověka volá {@see ToolMemoryErasure::company()} jobem {@see EraseTurnLog} (#298).
 *
 * @property string $id
 * @property string $company_id
 * @property string $turn_id
 * @property string $subject_type
 * @property string $subject_id
 * @property string $mode
 * @property string|null $scope_person_id
 * @property int $reply_seq
 * @property int $tool_index
 * @property string $tool_name
 * @property array<string, mixed> $input
 * @property string $result
 * @property bool $is_error
 * @property string $replay
 * @property array{boundary: string, ids: non-empty-list<string>, actions: list<string>}|null $about čeho se výsledek týká: hranice čtení, ID záznamů a ID akcí volání ({@see SnapshotVersions::about()}); `null` = ničeho
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $retain_until
 */
final class ToolRecord extends Model
{
    use HasUuids, MassPrunable;

    /** Výsledek se přehraje celý. */
    public const string REPLAY_FULL = 'full';

    /** Přehraje se jen vstup volání se značkou, výsledek se neuloží ({@see ToolOutcome::inputOnly()}). */
    public const string REPLAY_INPUT_ONLY = 'input_only';

    public $timestamps = false;

    protected $table = 'assistant_tool_records';

    protected $guarded = [];

    /**
     * Maže retenční role: aplikace mazat nesmí. Čas bere z databáze, stejně jako `retain_until`.
     *
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        return self::on(Connections::RETENTION)->whereRaw('retain_until <= now()');
    }

    protected function casts(): array
    {
        return [
            'input' => 'array',
            'reply_seq' => 'integer',
            'tool_index' => 'integer',
            'is_error' => 'boolean',
            'about' => 'array',
            'created_at' => 'immutable_datetime',
            'retain_until' => 'immutable_datetime',
        ];
    }
}
