<?php

namespace App\Domain\Calendar\Stored\BusyTime;

use App\Support\Tenancy\BelongsToCompany;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Obsazený čas člena (`busy_times`), bez soukromého důvodu. Čas je `tstzrange [od, do)`,
 * model ho čte jako `starts_at` a `ends_at`. Odkud obsazení je (`source`: věta řemeslníka
 * nebo vnější kalendář), kalendář nezajímá.
 *
 * @property string $id
 * @property string $membership_id
 * @property string $source
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 */
final class MemberBusyTime extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'busy_times';

    protected $guarded = [];

    protected static function booted(): void
    {
        self::addGlobalScope('during', fn (Builder $query) => $query->select('busy_times.*')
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
