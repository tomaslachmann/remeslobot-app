<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Company;

use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Assistant\Tools\JobsUnderReview;
use App\Domain\Company\Company;
use App\Domain\Events\CueSubject;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Jeden tvar řádku zakázky ve složce firmy (#263): fakta zakázky jako ve čtení zakázky (`CustomerJobs::facts`,
 * tedy název, stav a jestli má adresu), zákazník a jeho místnost (`room_id`, ať má Bára na koho ukázat), od kdy
 * zakázka je, jestli čeká na kontrolu řemeslníka a poslední pohyb: poslední krok deníku a poslední rozhodnutí
 * z tahů nad zakázkou i nad místností zákazníka. Skládá ho `CompanyJobItems` i termíny.
 */
final readonly class CompanyJobRows
{
    public function __construct(private JobsUnderReview $reviews) {}

    /**
     * Řádky zakázek `$jobs` jedním dotazem na část; čte ve firmě z `CompanyContext::run()` volajícího.
     *
     * @param  list<Job>  $jobs
     * @return array<string, array<string, mixed>> podle ID zakázky
     */
    public function of(array $jobs, CarbonImmutable $now): array
    {
        if ($jobs === []) {
            return [];
        }
        $timezone = Company::current()->timezone;
        $people = array_values(array_unique(array_map(fn (Job $job) => $job->customer_person_id, $jobs)));
        $names = Person::query()->whereIn('id', $people)->pluck('display_name', 'id');
        $rooms = RoomCustomer::roomIdsOfPeople($people);
        $jobIds = array_map(fn (Job $job) => $job->id, $jobs);
        $held = $this->reviews->among($jobIds);
        $roomIds = array_values($rooms);
        $steps = [...$this->latest('assistant_steps', CueSubject::JOB, $jobIds), ...$this->latest('assistant_steps', CueSubject::ROOM, $roomIds)];
        $decisions = [...$this->latest('assistant_decisions', CueSubject::JOB, $jobIds), ...$this->latest('assistant_decisions', CueSubject::ROOM, $roomIds)];
        $rows = [];

        foreach ($jobs as $job) {
            $room = $rooms[$job->customer_person_id] ?? null;
            $step = $this->newer($steps[$job->id] ?? null, $room === null ? null : ($steps[$room] ?? null));
            $decision = $this->newer($decisions[$job->id] ?? null, $room === null ? null : ($decisions[$room] ?? null));
            $rows[$job->id] = [
                ...CustomerJobs::facts($job),
                'customer_name' => $names[$job->customer_person_id] ?? null,
                ...($room === null ? [] : ['room_id' => $room]),
                'since' => IsoTimeRange::instantIn($job->created_at ?? $now, $timezone),
                ...(in_array($job->id, $held, true) ? ['under_review' => true] : []),
                ...($step === null ? [] : ['last_step' => $this->stamped($step, $timezone)]),
                ...($decision === null ? [] : ['last_decision' => $this->stamped($decision, $timezone)]),
            ];
        }

        return $rows;
    }

    /**
     * Poslední krok deníku (`assistant_steps`) nebo rozhodnutí (`assistant_decisions`) z tahů nad subjekty druhu
     * `$subjectType` s ID `$subjectIds`, jedním dotazem; podle ID subjektu.
     *
     * @param  list<string>  $subjectIds
     * @return array<string, array{kind: string, created_at: string}>
     */
    private function latest(string $table, string $subjectType, array $subjectIds): array
    {
        if ($subjectIds === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($subjectIds), '?'));
        $rows = $table === 'assistant_steps'
            ? DB::select("select distinct on (t.subject_id) t.subject_id as subject, s.kind, s.created_at from assistant_steps s join assistant_turns t on t.id = s.turn_id where t.subject_type = ? and t.subject_id in ({$marks}) order by t.subject_id, s.created_at desc, s.id desc", [$subjectType, ...$subjectIds])
            : DB::select("select distinct on (subject_id) subject_id as subject, kind, created_at from assistant_decisions where subject_type = ? and subject_id in ({$marks}) order by subject_id, created_at desc, id desc", [$subjectType, ...$subjectIds]);
        $bySubject = [];
        foreach ($rows as $row) {
            $fields = (array) $row;
            $subject = $fields['subject'] ?? null;
            $kind = $fields['kind'] ?? null;
            $createdAt = $fields['created_at'] ?? null;
            if (is_string($subject) && is_string($kind) && is_string($createdAt)) {
                $bySubject[$subject] = ['kind' => $kind, 'created_at' => $createdAt];
            }
        }

        return $bySubject;
    }

    /**
     * @param  array{kind: string, created_at: string}|null  $first
     * @param  array{kind: string, created_at: string}|null  $second
     * @return array{kind: string, created_at: string}|null
     */
    private function newer(?array $first, ?array $second): ?array
    {
        if ($first === null || $second === null) {
            return $first ?? $second;
        }

        return CarbonImmutable::parse($second['created_at']) > CarbonImmutable::parse($first['created_at']) ? $second : $first;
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
