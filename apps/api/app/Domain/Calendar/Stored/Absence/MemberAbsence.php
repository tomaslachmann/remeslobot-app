<?php

namespace App\Domain\Calendar\Stored\Absence;

use App\Domain\Calendar\Absence;
use App\Support\Tenancy\BelongsToCompany;
use App\Support\Time\LocalDate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Nepřítomnost člena (`absences`): celé dny `daterange [první den, den návratu)` v pásmu firmy.
 * Model čte začátek jako `first_day`; den návratu je generovaný sloupec `return_date`.
 *
 * @property string $id
 * @property string $membership_id
 * @property string $state `active`, nebo `ended`
 * @property int $version
 * @property string $first_day
 * @property string $return_date
 */
final class MemberAbsence extends Model
{
    use BelongsToCompany, HasUuids;

    public const string ACTIVE = 'active';

    protected $table = 'absences';

    protected $guarded = [];

    protected static function booted(): void
    {
        self::addGlobalScope('during', fn (Builder $query) => $query->select('absences.*')
            ->selectRaw('lower(during)::text as first_day'));
    }

    protected function casts(): array
    {
        return ['version' => 'integer'];
    }

    /** Ukončená nepřítomnost zůstává záznamem, jen žádný den nezabírá ({@see Absence::includes()}). */
    public function absence(): Absence
    {
        return new Absence(LocalDate::fromString($this->first_day), LocalDate::fromString($this->return_date), $this->state === self::ACTIVE);
    }
}
