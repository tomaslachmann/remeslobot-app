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
 * člověka se doplní, víc je otázka s možnostmi a poslední z nich je nová zakázka (orchestrátor
 * k #1163; odpověď přes #1149) a žádná, i u nového člověka, je značka „nová zakázka podle
 * `about`“, která nic nezakládá (#1164). Dokud `who` chybí nebo je nejasný, zakázka zůstane
 * prázdná. Hodnota, která pro člověka pořád platí (i zvolená řemeslníkem), se nemění.
 */
final readonly class JobFill implements SlotFill
{
    public const string SLOT = 'job';

    /** Víc otevřených zakázek člověka (schválil orchestrátor k #1163). */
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
        $jobs = array_map(self::value(...), is_string($personId) ? CompanyContext::run($companyId, fn () => $this->jobs->forPerson($personId)) : []);
        $options = count($jobs) > 1 ? [...$jobs, self::newJob()] : $jobs;

        if (in_array(self::key($current->value), array_map(self::key(...), $jobs === [] ? [self::newJob()] : $options), true)) {
            return $block;
        }
        $slot = Slot::empty(self::SLOT);

        return $block->with(match (count($jobs)) {
            0 => $slot->changed(self::newJob())->locked(),
            1 => $slot->changed($jobs[0])->locked(),
            default => $slot->unclear(new SlotQuestion(self::SLOT, self::QUESTION, $options)),
        });
    }

    private static function value(Job $job): SlotValue
    {
        return new SlotValue(['kind' => JobValue::NAME, 'job_id' => $job->id, 'title' => $job->title]);
    }

    private static function newJob(): SlotValue
    {
        return new SlotValue(['kind' => NewJobValue::NAME]);
    }

    /** Hodnota pro porovnání: druh a zakázka (název se mezitím mohl změnit); `null` u prázdného slotu. */
    private static function key(?SlotValue $value): ?string
    {
        if ($value === null) {
            return null;
        }
        [$kind, $job] = [$value->data['kind'] ?? '', $value->data['job_id'] ?? ''];

        return (is_string($kind) ? $kind : '').':'.(is_string($job) ? $job : '');
    }
}
