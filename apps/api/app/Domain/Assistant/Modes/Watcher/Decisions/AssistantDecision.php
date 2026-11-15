<?php

namespace App\Domain\Assistant\Modes\Watcher\Decisions;

use App\Support\Tenancy\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Rozhodnutí myslícího tahu (CONTEXT: Rozhodnutí, ADR 0044): kořen agregátu, vzniká jen přes
 * {@see Actions\RecordDecision}. Tah má nejvýš jedno.
 *
 * @property string $id
 * @property string $company_id
 * @property string $turn_id
 * @property string $subject_type
 * @property string $subject_id
 * @property DecisionKind $kind
 * @property DecisionReason $reason
 * @property string|null $note
 * @property CarbonImmutable|null $revisit_at
 * @property string|null $step_id
 * @property string|null $proposal_id
 * @property string $local_date
 */
final class AssistantDecision extends Model
{
    use BelongsToCompany, HasUuids;

    public const null UPDATED_AT = null;

    protected $table = 'assistant_decisions';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'kind' => DecisionKind::class,
            'reason' => DecisionReason::class,
            'revisit_at' => 'immutable_datetime',
        ];
    }
}
