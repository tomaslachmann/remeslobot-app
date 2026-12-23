<?php

namespace App\Domain\Assistant\Modes\Watcher\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuards;
use App\Domain\Assistant\Modes\Watcher\Decisions\AssistantDecision;
use App\Domain\Assistant\Subjects\PersonSubjects;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Erasure\LocksBeforeErasure;
use App\Domain\People\Person;

/**
 * Krok výmazu člověka pro myšlení parťáka (#298, díl 2; ADR 0040, ADR 0044): rozhodnutí (`assistant_decisions`) a podněty
 * (`assistant_cues`) nad subjekty člověka (jeho místnosti a zakázky, {@see PersonSubjects}) se smažou, i podněty, které
 * ještě čekají. Nesou jen ID a kódy, ale bez subjektu nemají smysl a čekající podnět by nad místností vymazaného budil
 * tah. Rozhodnutí a podněty firmy a cizích subjektů zůstávají.
 *
 * Maže se v transakci výmazu, takže odmítnutý výmaz nic nesmaže. Podněty mění každý jen pod zámkem firmy
 * ({@see CueGuards::lockCompany()}), v různém pořadí řádků; krok ho bere taky, jinak by se s nimi zamkl navzájem.
 * Sloučené podněty maže dřív než ty, do kterých se sloučily (cizí klíč `merged_into`).
 */
final readonly class ThinkingErasureStep implements ErasureStep, LocksBeforeErasure
{
    public function __construct(private TurnSubjects $subjects) {}

    public function name(): string
    {
        return 'assistant_thinking';
    }

    public function lock(ActionContext $context, array $personIds): void
    {
        CueGuards::lockCompany($context);
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        foreach ($this->subjects->all() as $subject) {
            if (! $subject instanceof PersonSubjects) {
                continue;
            }
            $ids = $subject->subjectIdsOf($personIds);
            AssistantDecision::query()->where('subject_type', $subject->name())->whereIn('subject_id', $ids)->delete();
            $cues = AssistantCue::query()->where('subject_type', $subject->name())->whereIn('subject_id', $ids);
            (clone $cues)->whereNotNull('merged_into')->delete();
            $cues->delete();
        }
    }
}
