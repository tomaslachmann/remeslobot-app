<?php

namespace Tests\Support\Assistant;

use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueVerdict;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\Night\NightGuard;
use Carbon\CarbonImmutable;

/**
 * Noční stráž podnětů ({@see NightGuard}, #2472) v testech: test, který si nastavil hodiny, má skutečnou stráž; test na
 * skutečných hodinách ji nemá. Jinak by každý test s tahem Hlídače, kterému na čase nezáleží, mezi 22:00 a 6:00 spadl.
 */
final readonly class NightForSetClock implements CueGuard
{
    private function __construct(private NightGuard $guard) {}

    public static function install(): void
    {
        app()->extend(NightGuard::class, fn (NightGuard $guard) => new self($guard));
    }

    public function name(): string
    {
        return $this->guard->name();
    }

    public function kinds(): array
    {
        return $this->guard->kinds();
    }

    public function verdict(AssistantCue $cue, CarbonImmutable $now): ?CueVerdict
    {
        return CarbonImmutable::hasTestNow() ? $this->guard->verdict($cue, $now) : null;
    }
}
