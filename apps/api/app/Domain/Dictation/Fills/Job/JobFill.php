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
 * prázdná. Hodnota, která pro člověka pořád platí (i zvolená řemeslníkem), se nemění. Každá hodnota
 * nese `person_id` člověka, pro kterého vznikla (review #1169 S1): po změně `who` se zakázka
 * přepočítá, i když druhá osoba nabízí stejnou možnost (nová zakázka).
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
        $id = $who->value->data['person_id'] ?? null;
        $personId = is_string($id) ? $id : null;
        $jobs = $personId === null ? [] : array_map(fn (Job $job) => self::value($job, $personId), CompanyContext::run($companyId, fn () => $this->jobs->forPerson($personId)));
        $newJob = self::newJob($personId);
        $options = count($jobs) > 1 ? [...$jobs, $newJob] : $jobs;

        if (in_array(self::key($current->value), array_map(self::key(...), $jobs === [] ? [$newJob] : $options), true)) {
            return $block;
        }
        $slot = Slot::empty(self::SLOT);

        return $block->with(match (count($jobs)) {
            0 => $slot->changed($newJob)->locked(),
            1 => $slot->changed($jobs[0])->locked(),
            default => $slot->unclear(new SlotQuestion(self::SLOT, self::QUESTION, $options)),
        });
    }

    private static function value(Job $job, string $personId): SlotValue
    {
        return new SlotValue(['kind' => JobValue::NAME, 'job_id' => $job->id, 'title' => $job->title, 'person_id' => $personId]);
    }

    /** Nový člověk bez `person_id` má `person_id` null. */
    private static function newJob(?string $personId): SlotValue
    {
        return new SlotValue(['kind' => NewJobValue::NAME, 'person_id' => $personId]);
    }

    /** Hodnota pro porovnání: druh, zakázka a člověk (název se mezitím mohl změnit); `null` u prázdného slotu. */
    private static function key(?SlotValue $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $parts = array_map(fn (string $field) => $value->data[$field] ?? null, ['kind', 'job_id', 'person_id']);

        return implode(':', array_map(fn (mixed $part) => is_string($part) ? $part : '', $parts));
    }
}
