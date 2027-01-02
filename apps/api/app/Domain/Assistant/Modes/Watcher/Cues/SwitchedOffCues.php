<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues;

use App\Domain\Rules\Activities\Activities;
use App\Domain\Rules\Activities\OptionalActivities;

/**
 * Podněty činností, které má firma dohodou vypnuté nebo o nich dohodu nemá (#2540). Ptá se stráž při probuzení i porada, když
 * bere podněty do ní slité: dohoda platí od chvíle, kdy vznikne, ne až pro další podněty.
 */
final readonly class SwitchedOffCues
{
    public function __construct(private OptionalActivities $optional, private Activities $activities) {}

    public function contains(AssistantCue $cue): bool
    {
        foreach ($this->optional->all() as $activity) {
            if ($activity instanceof CueActivity && $activity->startsFrom($cue->source_ref)) {
                return ! $this->activities->enabled($activity->name());
            }
        }

        return false;
    }
}
