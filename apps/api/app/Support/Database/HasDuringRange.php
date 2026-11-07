<?php

namespace App\Support\Database;

use App\Support\Time\TimeRange;
use Illuminate\Database\Eloquent\Builder;

/**
 * Model se sloupcem `during` typu `tstzrange [od, do)`: čte ho jako `starts_at` a `ends_at`
 * a jako {@see TimeRange}.
 */
trait HasDuringRange
{
    public static function bootHasDuringRange(): void
    {
        static::addGlobalScope('during', fn (Builder $query) => $query->select($query->qualifyColumn('*'))
            ->selectRaw('lower(during) as starts_at, upper(during) as ends_at'));
    }

    public function initializeHasDuringRange(): void
    {
        $this->mergeCasts(['starts_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime']);
    }

    public function during(): TimeRange
    {
        return new TimeRange($this->starts_at, $this->ends_at);
    }
}
