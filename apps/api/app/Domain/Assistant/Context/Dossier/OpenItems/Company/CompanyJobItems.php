<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Company;

use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItemSource;
use App\Domain\Company\Company;
use App\Domain\Events\CueSubject;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobLookup;
use App\Domain\People\Person;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Otevřené zakázky celé firmy pro poradu (#263, ADR 0044): jeden řádek na věc, od nejstarší: komu, co, od kdy
 * a co s ní Bára naposled udělala a rozhodla. Jen složka firmy (`company_wide`); u člověka a zakázky nic.
 * Víc zakázek, než je `$limit`, složka nenese (kolik jich je, říká `who.open_jobs`).
 */
final readonly class CompanyJobItems implements OpenItemSource
{
    public const string NAME = 'open_jobs';

    public function __construct(private JobLookup $jobs) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $now, int $limit): array
    {
        if (! isset($focus['company_wide'])) {
            return [];
        }
        $jobs = $this->jobs->open($limit);
        if ($jobs === []) {
            return [];
        }
        $ids = array_map(fn (Job $job) => $job->id, $jobs);
        $customers = Person::query()->whereIn('id', array_map(fn (Job $job) => $job->customer_person_id, $jobs))->pluck('display_name', 'id');
        $steps = $this->lastSteps($ids);
        $decisions = $this->lastDecisions($ids);
        $timezone = Company::current()->timezone;

        return array_map(fn (Job $job) => [
            'job_id' => $job->id,
            'customer_name' => $customers[$job->customer_person_id] ?? null,
            'title' => $job->title,
            'status' => $job->status->value,
            'since' => IsoTimeRange::instantIn($job->created_at ?? $now, $timezone),
            ...(isset($steps[$job->id]) ? ['last_step' => $this->stamped($steps[$job->id], $timezone)] : []),
            ...(isset($decisions[$job->id]) ? ['last_decision' => $this->stamped($decisions[$job->id], $timezone)] : []),
        ], $jobs);
    }

    /**
     * Poslední krok deníku k zakázkám `$jobIds` (z tahů nad zakázkou), jedním dotazem.
     *
     * @param  list<string>  $jobIds
     * @return array<string, array{kind: string, created_at: string}> podle ID zakázky
     */
    private function lastSteps(array $jobIds): array
    {
        return $this->byJob(DB::select(
            "select distinct on (t.subject_id) t.subject_id as job_id, s.kind, s.created_at from assistant_steps s join assistant_turns t on t.id = s.turn_id where t.subject_type = ? and t.subject_id in ({$this->marks($jobIds)}) order by t.subject_id, s.created_at desc, s.id desc",
            [CueSubject::JOB, ...$jobIds],
        ));
    }

    /**
     * Poslední rozhodnutí myslícího tahu k zakázkám `$jobIds`, jedním dotazem.
     *
     * @param  list<string>  $jobIds
     * @return array<string, array{kind: string, created_at: string}> podle ID zakázky
     */
    private function lastDecisions(array $jobIds): array
    {
        return $this->byJob(DB::select(
            "select distinct on (subject_id) subject_id as job_id, kind, created_at from assistant_decisions where subject_type = ? and subject_id in ({$this->marks($jobIds)}) order by subject_id, created_at desc, id desc",
            [CueSubject::JOB, ...$jobIds],
        ));
    }

    /**
     * @param  array<array-key, mixed>  $rows  řádky s `job_id`, `kind` a `created_at`
     * @return array<string, array{kind: string, created_at: string}>
     */
    private function byJob(array $rows): array
    {
        $byJob = [];
        foreach ($rows as $row) {
            $fields = (array) $row;
            $jobId = $fields['job_id'] ?? null;
            $kind = $fields['kind'] ?? null;
            $createdAt = $fields['created_at'] ?? null;
            if (is_string($jobId) && is_string($kind) && is_string($createdAt)) {
                $byJob[$jobId] = ['kind' => $kind, 'created_at' => $createdAt];
            }
        }

        return $byJob;
    }

    /** @param  list<string>  $values */
    private function marks(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }

    /**
     * @param  array{kind: string, created_at: string}  $row
     * @return array{kind: string, at: string}
     */
    private function stamped(array $row, Timezone $timezone): array
    {
        return ['kind' => $row['kind'], 'at' => IsoTimeRange::instantIn(CarbonImmutable::parse($row['created_at']), $timezone)];
    }
}
