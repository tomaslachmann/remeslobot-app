<?php

namespace App\Domain\Assistant\Sources\Cue;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Sources\TurnSource;
use App\Domain\Assistant\Starts\Cue\CueStart;
use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Domain\Assistant\Tools\TurnTool;

/**
 * Myslící tah z podnětů (#1093): vstupem jsou podněty, které tah zabral ({@see CueStart}), tedy
 * podněty s jeho `turn_id`, v pořadí `due_at`. Nejsou to zprávy subjektu, proto historie sahá až do
 * konce a zákazník po záloze nic nedostane (ADR 0044).
 *
 * TODO(#1146): obal podnětu `{source: 'cue', kind, source_ref, due_at}` (vrstva 6); zatím jde
 * modelu druh podnětu v obalu vstupu. Člověka subjektu tah z podnětů nezná, ukáže ho až složka.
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
        $cues = AssistantCue::ofSubject($turn->subjectType, $turn->subjectId)
            ->where('turn_id', $turn->id)
            ->orderBy('due_at')->orderBy('id')->get();

        return new TurnInputs(
            array_values($cues->map(fn (AssistantCue $cue) => new TurnInput($cue->id, self::SOURCE, $cue->kind->value, $cue->due_at))->all()),
            null,
            historyToEnd: true,
        );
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
