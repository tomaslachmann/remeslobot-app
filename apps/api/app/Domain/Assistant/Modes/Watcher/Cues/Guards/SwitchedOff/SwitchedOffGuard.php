<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards\SwitchedOff;

use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueDropReason;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueVerdict;
use App\Domain\Assistant\Modes\Watcher\Cues\SwitchedOffCues;
use Carbon\CarbonImmutable;

/**
 * Podnět volitelné činnosti pustí k myšlení, jen když ji má firma zapnutou ({@see SwitchedOffCues}, #2540). Ptá se při probuzení,
 * ne při vzniku podnětu: vypnutí tak platí i pro podněty už založené (faktury už vystavené) a po zapnutí nechybí ty,
 * které vznikly mezitím. Podnět, na který přišla řada při vypnuté činnosti, se zpětně nevrací.
 */
final readonly class SwitchedOffGuard implements CueGuard
{
    public function __construct(private SwitchedOffCues $switchedOff) {}

    public function name(): string
    {
        return 'switched_off';
    }

    public function kinds(): array
    {
        return CueKind::cases();
    }

    public function verdict(AssistantCue $cue, CarbonImmutable $now): ?CueVerdict
    {
        return $this->switchedOff->contains($cue) ? CueVerdict::drop(CueDropReason::ActivityOff) : null;
    }
}
