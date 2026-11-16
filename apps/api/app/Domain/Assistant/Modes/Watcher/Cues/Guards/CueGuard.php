<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards;

use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\WatcherServiceProvider;
use App\Support\Registry\Named;
use Carbon\CarbonImmutable;

/**
 * Stráž podnětů (ADR 0044): pojistka ceny a frekvence proti spuštění bez konce. Není to pravidlo,
 * kdy se má Bára ozvat: to rozhoduje její myšlení, a jestli se nad člověkem zamyslí, ví až ona.
 * Modul v podsložce `Guards/<Stráž>` registrovaný pod {@see WatcherServiceProvider::CUE_GUARDS},
 * jádro se podle stráže ani druhu podnětu nevětví. Čte ve firmě z `CompanyContext::run()` volajícího.
 */
interface CueGuard extends Named
{
    /**
     * Druhy podnětů, na které stráž dohlíží; ostatní ji neminou omylem, jen se jich netýká.
     *
     * @return list<CueKind>
     */
    public function kinds(): array;

    /** Co s podnětem, když ho stráž nepustí; `null`, když ho pustí k další stráži. */
    public function verdict(AssistantCue $cue, CarbonImmutable $now): ?CueVerdict;
}
