<?php

namespace App\Domain\Scheduling;

use App\Support\Tenancy\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Příští běh jedné činnosti jedné firmy (`scheduled_activities`). Činnost bez příštího běhu řádek nemá. Zapisuje ho
 * {@see Actions\PlanActivity}; `run_at` navíc posune výběr splatných ({@see RunDueActivitiesCommand}).
 *
 * @property string $id
 * @property string $company_id
 * @property string $activity
 * @property string $scheduled_for
 * @property CarbonImmutable $run_at
 */
final class ActivityPlan extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'scheduled_activities';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['run_at' => 'immutable_datetime'];
    }
}
