<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards\Night;

use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueVerdict;
use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\QuietHours;
use Carbon\CarbonImmutable;

/**
 * V noci (22:00–06:00 času firmy, {@see QuietHours::nightOver()}) řemeslníkovi od Hlídače nepřijde nic (#2472, zakladatel
 * 26. 12. 2026: má držet do rána všechny své otázky řemeslníkovi? „Ano, všechny do rána (Doporučeno)“). Podnět proto v noci
 * nevezme tah a počká na ráno, ať vznikl z čehokoli; ráno ho posoudí ostatní stráže.
 *
 * V registru je první, protože řemeslníkovi píše i kód po verdiktu jiné stráže: oznámení o nevyřešené srážce
 * (`CollisionRetries`) a o změně termínu, jejíž podnět stráž zahodila nebo sloučila do porady (`SkippedCueCovers`).
 *
 * Porady se netýká: její čas je dohoda s řemeslníkem (`briefing_time`), takže poradu v 5:30 dostane, jak si řekl.
 */
final readonly class NightGuard implements CueGuard
{
    public function name(): string
    {
        return 'night';
    }

    public function kinds(): array
    {
        return [CueKind::Event, CueKind::Timer, CueKind::Revisit];
    }

    public function verdict(AssistantCue $cue, CarbonImmutable $now): ?CueVerdict
    {
        $morning = QuietHours::nightOver(Company::current(), $now);

        return $now->lessThan($morning) ? CueVerdict::postpone($morning, $now) : null;
    }
}
