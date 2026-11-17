<?php

namespace App\Domain\Dictation\Fills\Job;

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Sentences\SentenceSlots;
use App\Domain\Crystallization\Slots\Slot;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotState;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Crystallization\Values\Job\JobValue;
use App\Domain\Crystallization\Values\NewJob\NewJobValue;
use App\Domain\Dictation\Fills\SlotFill;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobLookup;
use App\Support\Tenancy\CompanyContext;

/**
 * Zakázka bloku podle člověka `who` (#1163; rozhodnutí manažera v #269): jediná otevřená zakázka
 * člověka se doplní, víc je otázka s možnostmi (odpověď přes #1149) a žádná, i u nového člověka,
 * je značka „nová zakázka podle `about`“, která nic nezakládá (#1164). Dokud `who` chybí nebo je
 * nejasný, zakázka zůstane prázdná. Zakázka, která k člověku pořád patří, se nemění.
 */
final readonly class JobFill implements SlotFill
{
    public const string SLOT = 'job';

    /** Víc otevřených zakázek člověka (text v tónu ostatních otázek; #269 ho neurčuje). */
    public const string QUESTION = 'Ke které zakázce to patří?';

    public function __construct(private JobLookup $jobs) {}

    public function slot(): string
    {
        return self::SLOT;
    }

    public function fill(string $companyId, Block $block): Block
    {
        $who = $block->slot(SentenceSlots::WHO);
        $current = $block->slot(self::SLOT);

        if ($who->value === null || $who->state === SlotState::Unclear) {
            return $current->state === SlotState::Empty ? $block : $block->with(Slot::empty(self::SLOT));
        }
        $personId = $who->value->data['person_id'] ?? null;
        $jobs = is_string($personId) ? CompanyContext::run($companyId, fn () => $this->jobs->forPerson($personId)) : [];

        if (in_array($current->value?->data['job_id'] ?? null, array_map(fn (Job $job) => $job->id, $jobs), true)) {
            return $block;
        }
        $slot = Slot::empty(self::SLOT);

        return $block->with(match (count($jobs)) {
            0 => $slot->changed(new SlotValue(['kind' => NewJobValue::NAME]))->locked(),
            1 => $slot->changed(self::value($jobs[0]))->locked(),
            default => $slot->unclear(new SlotQuestion(self::SLOT, self::QUESTION, array_map(self::value(...), $jobs))),
        });
    }

    private static function value(Job $job): SlotValue
    {
        return new SlotValue(['kind' => JobValue::NAME, 'job_id' => $job->id, 'title' => $job->title]);
    }
}
