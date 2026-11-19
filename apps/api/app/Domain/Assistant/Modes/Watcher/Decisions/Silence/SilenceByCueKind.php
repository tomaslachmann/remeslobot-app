<?php

namespace App\Domain\Assistant\Modes\Watcher\Decisions\Silence;

use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use Illuminate\Support\Facades\DB;

/**
 * Metrika mlčení Hlídače (#1138): podíl myslících tahů, které skončily `stay_silent`, po druhu podnětu
 * ({@see CueKind}). Čte rozhodnutí spojená s podněty podle tahu
 * úzkou funkcí `assistant_silence_by_cue_kind` (počty napříč firmami, bez osobních údajů).
 */
final class SilenceByCueKind
{
    /**
     * @return list<array{cue_kind: string, turns: int, silent: int, share: float}> podíl `silent` z tahů od dne `$since`
     */
    public static function since(string $since): array
    {
        /** @var list<object{cue_kind: string, turns: int|string, silent: int|string}> $rows */
        $rows = DB::select('select * from assistant_silence_by_cue_kind(?)', [$since]);

        return array_map(function (object $row): array {
            $turns = (int) $row->turns;
            $silent = (int) $row->silent;

            return ['cue_kind' => $row->cue_kind, 'turns' => $turns, 'silent' => $silent, 'share' => $turns === 0 ? 0.0 : (float) ($silent / $turns)];
        }, $rows);
    }
}
