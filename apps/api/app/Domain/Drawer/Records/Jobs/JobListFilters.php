<?php

namespace App\Domain\Drawer\Records\Jobs;

use App\Domain\Drawer\Records\FilterSchema;
use App\Domain\Drawer\Records\RecordQuery;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobStatus;
use App\Domain\Jobs\JobStatusPolicy;
use App\Support\Time\Timezone;
use Illuminate\Database\Eloquent\Builder;

/** Filtry výpisu a hledání druhu záznamu `jobs` (pro záznamy s `job_id` je {@see JobFilter}): jejich popis pro Báru i zúžení dotazu (zákazník, stav, rozdělaná či hotová, období). */
final readonly class JobListFilters
{
    private const string STATUS = 'status';

    public function __construct(private JobStatusPolicy $policy) {}

    public function schema(): FilterSchema
    {
        // Výčet stavů v popisu filtru je z téže politiky jako filtr sám, ať se popis pro Báru nerozejde s chováním.
        $open = $this->openStatuses();
        $closed = array_values(array_diff(array_column(JobStatus::cases(), 'value'), $open));

        return new FilterSchema([
            FilterSchema::PERSON => FilterSchema::reference('Zákazník zakázky.'),
            self::STATUS => FilterSchema::oneOf(array_column(JobStatus::cases(), 'value'), 'Kde práce je: enquiry poptávka, quoted nabídnuto, agreed domluveno, in_progress probíhá, completed dokončeno, lost ztraceno, cancelled zrušeno.'),
            JobsRecordKind::STATE => FilterSchema::oneOf([JobsRecordKind::OPEN, JobsRecordKind::CLOSED], 'Rozdělané, nebo hotové: open ještě běží ('.implode(', ', $open).'), closed je uzavřená ('.implode(', ', $closed).').'),
            ...FilterSchema::period('Vznik zakázky'),
        ]);
    }

    /**
     * @param  Builder<Job>  $records
     * @return Builder<Job>
     */
    public function apply(Builder $records, RecordQuery $query, Timezone $timezone): Builder
    {
        [$from, $until] = $query->period($timezone);

        if (($person = $query->personId()) !== null) {
            $records->where('customer_person_id', $person);
        }
        if ($query->filter(self::STATUS) !== null) {
            $records->where('status', $query->filter(self::STATUS));
        }
        if ($query->filter(JobsRecordKind::STATE) !== null) {
            $open = $this->openStatuses();
            $query->filter(JobsRecordKind::STATE) === JobsRecordKind::OPEN ? $records->whereIn('status', $open) : $records->whereNotIn('status', $open);
            Job::withoutCreatedByMistake($records);
        }
        if ($from !== null) {
            $records->where('created_at', '>=', $from);
        }
        if ($until !== null) {
            $records->where('created_at', '<', $until);
        }

        return $records;
    }

    /**
     * Hodnoty stavů rozdělané zakázky; jediné místo, odkud je bere filtr i jeho popis.
     *
     * @return list<string>
     */
    private function openStatuses(): array
    {
        return array_column($this->policy->openStatuses(), 'value');
    }
}
