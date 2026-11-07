<?php

namespace App\Domain\Calendar\Stored\BusyTime;

use App\Support\Database\HasDuringRange;
use App\Support\Tenancy\BelongsToCompany;
use Carbon\CarbonImmutable;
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
    use BelongsToCompany, HasDuringRange, HasUuids;

    protected $table = 'busy_times';

    protected $guarded = [];
}
