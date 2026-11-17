<?php

namespace App\Domain\Assistant\Sources\Cue;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Sources\TurnSource;
use App\Domain\Assistant\Starts\Cue\CueStart;
use App\Domain\Assistant\Subjects\ExistingSubject;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Domain\Assistant\Tools\TurnTool;
use App\Support\Time\IsoTimeRange;

/**
 * Myslící tah z podnětů (#1093): vstupem jsou podněty, které tah zabral ({@see CueStart}), tedy
 * podněty s jeho `turn_id`, v pořadí `due_at`. Nejsou to zprávy subjektu, proto historie sahá až do
 * konce a zákazník po záloze nic nedostane (ADR 0044).
 *
 * Model dostane podnět v jeho obalu `{source: 'cue', kind, source_ref, due_at}` ({@see self::envelope()}, vrstva 6).
 * Člověka subjektu tah z podnětů nezná, ukáže ho složka (vrstva 5).
 *
 * Subjekt, který mezitím zmizel, vstupy nemá: tah skončí zálohou bez volání modelu (`inputs_gone`),
 * nikomu nic nepředá a nespadne. Složku by nad ním ani složit nešlo.
 */
final readonly class CueSource implements TurnSource
{
    public const string SOURCE = 'cue';

    public function name(): string
    {
        return CueStart::TRIGGER;
    }

    public function inputs(AssistantTurn $turn, TurnSubject $subject, array $channels): TurnInputs
    {
        if ($subject instanceof ExistingSubject && ! $subject->existsInCompany($turn->subjectId)) {
            return new TurnInputs([], null);
        }
        $cues = AssistantCue::ofSubject($turn->subjectType, $turn->subjectId)
            ->where('turn_id', $turn->id)
            ->orderBy('due_at')->orderBy('id')->get();

        return new TurnInputs(
            array_values($cues->map(fn (AssistantCue $cue) => new TurnInput($cue->id, self::SOURCE, $cue->kind->value, $cue->due_at, ownEnvelope: self::envelope($cue)))->all()),
            null,
            historyToEnd: true,
        );
    }

    /**
     * Obal podnětu (vrstva 6, #224): podnět není zpráva od zákazníka, takže nemá `received_at` ani `body`.
     * Druh říká, proč se Bára zamýšlí, `source_ref`, z čeho podnět vznikl; co se u subjektu stalo,
     * ukáže složka (vrstva 5). `due_at` v pásmu firmy z `CompanyContext` volajícího (#663).
     *
     * @return array<string, string>
     */
    private static function envelope(AssistantCue $cue): array
    {
        return [
            'source' => self::SOURCE,
            'kind' => $cue->kind->value,
            'source_ref' => $cue->source_ref,
            'due_at' => IsoTimeRange::instantIn($cue->due_at, TurnClock::timezone()),
        ];
    }

    /** Podnět, který přijde za běhu, vezme další tah. */
    public function arrived(AssistantTurn $turn, TurnSubject $subject, array $channels): TurnInputs
    {
        return new TurnInputs([], null);
    }

    public function checkFacts(AssistantTurn $turn): array
    {
        return [];
    }

    public function templateOnFallback(): bool
    {
        return false;
    }

    public function refusal(TurnTool $tool): ?string
    {
        return null;
    }

    public function followsUp(): bool
    {
        return false;
    }
}
