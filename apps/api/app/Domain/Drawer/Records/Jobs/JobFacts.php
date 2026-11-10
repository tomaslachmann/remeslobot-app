<?php

namespace App\Domain\Drawer\Records\Jobs;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Side;
use App\Domain\Drawer\Records\Jobs\Sentences\JobSentence;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobStatus;

/**
 * Fakta o zakázce, ze kterých kód určí větu stavu ({@see JobSentence}): jen data, nic z textu
 * (ADR 0041). Načítají se naráz pro všechny zakázky stránky, ne dotazem na každý řádek.
 */
final readonly class JobFacts
{
    /**
     * @param  list<Side>  $awaitedSides  strany, na které čeká některý termín zakázky
     */
    public function __construct(public JobStatus $status, public array $awaitedSides) {}

    /** Čeká některý termín zakázky (podržení, nabídnutý čas, přesun) na stranu `$side`? */
    public function awaits(Side $side): bool
    {
        return in_array($side, $this->awaitedSides, true);
    }

    /**
     * Fakta zakázek jedním dotazem na termíny, ve firmě z `CompanyContext::run()` (RLS).
     *
     * @param  list<Job>  $jobs
     * @return array<string, self> podle ID zakázky
     */
    public static function load(array $jobs): array
    {
        if ($jobs === []) {
            return [];
        }
        $sides = [];
        $pending = Appointment::query()
            ->whereIn('job_id', array_map(fn (Job $job) => $job->id, $jobs))
            ->whereIn('state', array_column(Side::awaitingStates(), 'value'))
            ->get(['job_id', 'state']);
        foreach ($pending as $appointment) {
            foreach (Side::cases() as $side) {
                if ($side->awaiting() === $appointment->state) {
                    $sides[$appointment->job_id][$side->value] = $side;
                }
            }
        }

        $facts = [];
        foreach ($jobs as $job) {
            $facts[$job->id] = new self($job->status, array_values($sides[$job->id] ?? []));
        }

        return $facts;
    }
}
