<?php

namespace App\Domain\Dictation\Records;

use App\Support\Tenancy\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Přijaté okno diktátu (CONTEXT: Okno diktátu): `seq`, jestli ho zpracoval model živě, jeho tah
 * a co model do slotů nedal. Zastaralé okno se nezapisuje.
 *
 * @property string $id
 * @property string $company_id
 * @property string $dictation_id
 * @property int $seq
 * @property bool $live
 * @property string $outcome
 * @property string|null $turn_id
 * @property string|null $remainder
 * @property CarbonImmutable $received_at
 */
final class WindowRecord extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'dictation_windows';

    protected $guarded = [];

    /** Čas s mikrosekundami. */
    protected $dateFormat = 'Y-m-d H:i:s.uO';

    protected function casts(): array
    {
        return ['seq' => 'integer', 'live' => 'boolean', 'received_at' => 'immutable_datetime'];
    }
}
