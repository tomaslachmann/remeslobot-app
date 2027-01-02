<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues;

use App\Domain\Rules\Activities\OptionalActivity;

/** Volitelná činnost, kterou Bára začíná podnětem (#2540). Podnět vypnuté činnosti k myšlení nejde ({@see SwitchedOffCues}). */
interface CueActivity extends OptionalActivity
{
    /** Začíná podnětem s tímhle zdrojem práce této činnosti? */
    public function startsFrom(string $sourceRef): bool;
}
