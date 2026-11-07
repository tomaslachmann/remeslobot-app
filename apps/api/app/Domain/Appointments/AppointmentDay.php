<?php

namespace App\Domain\Appointments;

use App\Support\Database\HasDuringRange;
use App\Support\Tenancy\BelongsToCompany;
use Carbon\CarbonImmutable;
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
    use BelongsToCompany, HasDuringRange;

    protected $table = 'appointment_days';

    protected $guarded = [];

    protected $keyType = 'string';

    public $incrementing = false;
}
