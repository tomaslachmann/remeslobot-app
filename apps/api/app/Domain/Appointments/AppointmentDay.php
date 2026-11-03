<?php

namespace App\Domain\Appointments;

use App\Support\Tenancy\BelongsToCompany;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Část termínu v jednom dni (`appointment_days`); vícedenní práce má víc částí. Čas je
 * `tstzrange [od, do)`, model ho čte jako `starts_at` a `ends_at`. Stav je kopie stavu
 * termínu, kterou drží databáze (EXCLUDE nad domluvenými částmi).
 *
 * @property string $id
 * @property string $appointment_id
 * @property string $worker_user_id
 * @property string $local_date
 * @property string $state
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 */
final class AppointmentDay extends Model
{
    use BelongsToCompany;

    protected $table = 'appointment_days';

    protected $guarded = [];

    protected $keyType = 'string';

    public $incrementing = false;

    protected static function booted(): void
    {
        static::addGlobalScope('during', fn (Builder $query) => $query->select('appointment_days.*')
            ->selectRaw('lower(during) as starts_at, upper(during) as ends_at'));
    }

    protected function casts(): array
    {
        return ['starts_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime'];
    }

    public function during(): TimeRange
    {
        return new TimeRange($this->starts_at, $this->ends_at);
    }
}
