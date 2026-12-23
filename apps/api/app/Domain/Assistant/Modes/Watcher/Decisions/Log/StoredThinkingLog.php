<?php

namespace App\Domain\Assistant\Modes\Watcher\Decisions\Log;

use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Decisions\AssistantDecision;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionKind;
use App\Domain\Assistant\Thinking\ThinkingLog;
use App\Domain\Events\EventLog;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * Myšlení z `assistant_cues` a `assistant_decisions` pro deník (#197). Podnět patří k tahu, který ho vzal
 * (`turn_id`), rozhodnutí k tahu, který jím skončil. Čte ve firmě z `CompanyContext::run()` volajícího (RLS).
 *
 * Dny se počítají výrazem nad `created_at`, takže dotaz projde rozhodnutí celé firmy (index tabulky začíná subjektem).
 * Pro pilot to stačí: rozhodnutí je nejvýš tolik, kolik za den dovolí stropy tahů. Index nad dnem v pásmu firmy by
 * musel pásmo znát; až bude výpis pomalý, patří sem index `(company_id, created_at)` a rozsah okamžiků místo dne.
 *
 * TODO(#298): rozhodnutí o vymazaném člověku se tu ukazují dál (ID, druh, důvod); výmaz a retence rozhodnutí.
 *
 * @phpstan-import-type Decision from ThinkingLog
 */
final readonly class StoredThinkingLog implements ThinkingLog
{
    /** Den, kdy Bára rozhodla, v pásmu firmy. `local_date` to není: u „podívám se znovu“ je to den odloženého podnětu. */
    private const string DAY = '(assistant_decisions.created_at at time zone ?)::date';

    public function __construct(private EventLog $events) {}

    public function ofTurns(array $turnIds): array
    {
        if ($turnIds === []) {
            return [];
        }
        $cues = AssistantCue::query()->whereIn('turn_id', $turnIds)->orderBy('due_at')->orderBy('id')->get();
        // Podnět z události nese její ID; z čeho vznikl jiný podnět (tah, lhůta, porada), v logu událostí není.
        $events = $this->events->findByIds(array_values(array_unique(array_map(fn (AssistantCue $cue) => $cue->source_ref, $cues->all()))));
        $thoughts = [];
        foreach (AssistantDecision::query()->whereIn('turn_id', $turnIds)->get() as $decision) {
            $thoughts[$decision->turn_id] = ['cues' => [], 'decision' => self::decision($decision)];
        }
        foreach ($cues as $cue) {
            $thoughts[(string) $cue->turn_id] ??= ['cues' => [], 'decision' => null];
            $thoughts[(string) $cue->turn_id]['cues'][] = ['kind' => $cue->kind->value, 'due_at' => $cue->due_at, 'event' => ($events[$cue->source_ref] ?? null)?->type];
        }

        return $thoughts;
    }

    public function days(string $timezone, ?string $before, int $limit): array
    {
        $found = AssistantDecision::query()->when($before !== null, fn (Builder $days) => $days->whereRaw(self::DAY.' < ?', [$timezone, $before]))
            ->selectRaw(self::DAY.' as day, count(*) as considered', [$timezone])->groupBy('day')->orderByDesc('day')->limit($limit)->get();
        $days = [];
        foreach ($found as $row) {
            $date = $row->getAttribute('day');
            $considered = $row->getAttribute('considered');
            $days[is_string($date) ? $date : throw new LogicException('Den zvažování nemá datum.')] = is_numeric($considered) ? (int) $considered : 0;
        }
        if ($days === []) {
            return [];
        }
        $silent = array_fill_keys(array_keys($days), []);
        $decisions = AssistantDecision::query()->whereIn('kind', [DecisionKind::Silent->value, DecisionKind::Revisit->value])
            ->whereRaw(self::DAY.' between ? and ?', [$timezone, min(array_keys($days)), max(array_keys($days))])
            ->select('assistant_decisions.*')->selectRaw(self::DAY.' as day', [$timezone])->orderByDesc('created_at')->orderByDesc('id')->get();
        foreach ($decisions as $decision) {
            $day = $decision->getAttribute('day');
            $silent[is_string($day) ? $day : throw new LogicException('Rozhodnutí nemá den.')][] = self::decision($decision);
        }

        return array_map(fn (string $date, int $considered) => ['date' => $date, 'considered' => $considered, 'silent' => count($silent[$date]), 'decisions' => $silent[$date]], array_keys($days), array_values($days));
    }

    /** @return Decision */
    private static function decision(AssistantDecision $decision): array
    {
        return [
            'id' => $decision->id,
            'subject_type' => $decision->subject_type,
            'subject_id' => $decision->subject_id,
            'kind' => $decision->kind->value,
            'reason' => $decision->reason->value,
            'note' => $decision->note,
            'revisit_at' => $decision->revisit_at,
            'decided_at' => $decision->created_at instanceof DateTimeInterface ? CarbonImmutable::instance($decision->created_at) : throw new LogicException('Rozhodnutí nemá čas vzniku.'),
        ];
    }
}
