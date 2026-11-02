<?php

namespace App\Domain\Calendar;

use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Pracovní doba člena, která nahrazuje firemní výchozí úseky.
 *
 * @property string $id
 * @property array<mixed>|null $working_hours
 * @property int $version
 */
final class CalendarMemberWorkingHours extends Model
{
    use BelongsToCompany, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['working_hours' => 'array', 'version' => 'integer'];
    }
}
