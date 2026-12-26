<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards\Night;

use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueVerdict;
use App\Domain\Company\Company;
use App\Domain\Events\EventLog;
use App\Domain\Proposals\TradesmanDecisions;
use App\Domain\Rooms\Outbound\QuietHours;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;

/**
 * V noci (22:00–06:00 času firmy, {@see QuietHours::nightOver()}) řemeslníkovi od Hlídače nepřijde nic, co není odpovědí
 * na jeho vlastní čin (#2472, #2480). Podnět proto v noci nevezme tah a počká na ráno, ať vznikl z čehokoli; ráno ho
 * posoudí ostatní stráže (zakladatel 26. 12. 2026: „Ano, všechny do rána (Doporučeno)“).
 *
 * Projde jen podnět z karty, kterou řemeslník sám právě rozhodl ({@see TradesmanDecisions::behind()}): je vzhůru a čeká
 * reakci (zakladatel 26. 12. 2026: „Vyřídit hned“). „Právě“ je `assistant.cues.customer_step_minutes`, tatáž doba, po
 * které `UnsentAnswerGuard` bere řemeslníka jako mlčícího: připomenutí po mlčení i podnět, který se zdržel déle, tak
 * počká na ráno. Ostatní stráže platí i pro něj, každá svou lhůtu počítá sama.
 *
 * V registru je první, protože řemeslníkovi píše i kód po verdiktu jiné stráže: oznámení o nevyřešené srážce
 * (`CollisionRetries`) a o změně termínu, jejíž podnět stráž zahodila nebo sloučila do porady (`SkippedCueCovers`).
 *
 * Porady se netýká: její čas je dohoda s řemeslníkem (`briefing_time`), takže poradu v 5:30 dostane, jak si řekl.
 */
final readonly class NightGuard implements CueGuard
{
    public function __construct(private EventLog $events, private TradesmanDecisions $decisions) {}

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

        return $now->lessThan($morning) && ! $this->answersTradesman($cue, $now) ? CueVerdict::postpone($morning, $now) : null;
    }

    private function answersTradesman(AssistantCue $cue, CarbonImmutable $now): bool
    {
        $event = $this->events->findById($cue->source_ref);
        $decidedAt = $event === null ? null : $this->decisions->behind($event);

        return $decidedAt !== null && $now->lessThan($decidedAt->addMinutes(Config::integer('assistant.cues.customer_step_minutes')));
    }
}
