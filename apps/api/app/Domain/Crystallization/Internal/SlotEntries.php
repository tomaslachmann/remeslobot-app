<?php

namespace App\Domain\Crystallization\Internal;

use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Delta\SlotCorrection;
use App\Domain\Crystallization\Slots\SlotQuestion;

/**
 * Položky jednoho okna k jednomu slotu. Uvádí-li okno tentýž slot víckrát ve `zmeny`,
 * `opravy` nebo `nejasne`, je to rozpor a stabilizátor slot nezmění.
 */
final class SlotEntries
{
    public ?SlotChange $change = null;

    public ?SlotCorrection $correction = null;

    public ?SlotQuestion $question = null;

    public bool $conflicting = false;

    /** @return array<string, self> podle klíče slotu, v pořadí prvního výskytu */
    public static function of(Delta $delta): array
    {
        $entries = [];

        foreach ($delta->changes as $change) {
            $entries[$change->slot] ??= new self;
            $entries[$change->slot]->change = $change;
        }

        foreach ($delta->corrections as $correction) {
            $entries[$correction->slot] ??= new self;
            $entries[$correction->slot]->correction = $correction;
        }

        foreach ($delta->questions as $question) {
            $entries[$question->slot] ??= new self;
            $entries[$question->slot]->question = $question;
        }

        foreach ([$delta->changes, $delta->corrections, $delta->questions] as $list) {
            foreach (array_count_values(array_map(fn (SlotChange|SlotCorrection|SlotQuestion $entry) => $entry->slot, $list)) as $slot => $count) {
                $entries[$slot]->conflicting = $entries[$slot]->conflicting || $count > 1;
            }
        }

        return $entries;
    }

    /** Okno slot zmínilo (`zmeny` nebo `nejasne`), takže v tomto okně neztuhne. */
    public function mentions(): bool
    {
        return $this->change !== null || $this->question !== null;
    }
}
