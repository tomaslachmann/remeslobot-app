<?php

namespace App\Domain\Calendar;

use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Nastavení pracovní doby a délky zaměření jedné firmy.
 *
 * @property string $id
 * @property array<mixed> $working_hours
 * @property int $survey_minutes
 * @property int $version
 */
final class CalendarSettings extends Model
{
    use BelongsToCompany, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['working_hours' => 'array', 'survey_minutes' => 'integer', 'version' => 'integer'];
    }
}
