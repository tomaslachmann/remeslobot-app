<?php

namespace App\Domain\Appointments;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsJob;
use App\Domain\Jobs\Job;
use App\Support\Memo\ScopedMemo;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Zakázka, ke které termín patří (`appointments.job_id`), ve firmě z `CompanyContext::run()` (RLS):
 * pro místa, která u termínu potřebují celou zakázku, ne jen její název z části termínu.
 */
final class AppointmentJob
{
    /**
     * Zakázka termínu pro akci, která ji deklaruje ({@see ConcernsJob}). Termín jiné firmy nenajde (404, jako akce sama).
     *
     * @throws ModelNotFoundException
     */
    public static function ofAppointment(string $appointmentId): string
    {
        return ScopedMemo::remember(self::key($appointmentId), fn (): string => AggregateLookup::find(Appointment::class, $appointmentId)->job_id);
    }

    /**
     * Přednačte zakázky termínů `$ids` jedním dotazem pro běh {@see ScopedMemo} (výpis karet), ať se na ně
     * {@see self::ofAppointment()} neptá po jednom. Mimo běh nic nepamatuje.
     *
     * @param  list<string>  $ids  malými písmeny, jak je vrací databáze
     */
    public static function preload(array $ids): void
    {
        /** @var array<string, string> $jobs */
        $jobs = $ids === [] ? [] : Appointment::query()->whereKey($ids)->pluck('job_id', 'id')->all();
        foreach ($jobs as $id => $job) {
            ScopedMemo::remember(self::key($id), fn (): string => $job);
        }
    }

    private static function key(string $appointmentId): string
    {
        return self::class.':'.strtolower($appointmentId);
    }

    /**
     * Zakázky termínů `$ids` jedním dotazem pro výpis, v jakémkoli stavu. Termín, který ve firmě
     * není, chybí.
     *
     * @param  list<string>  $ids  malými písmeny, jak je vrací databáze
     * @return array<string, Job> zakázka podle ID termínu
     */
    public static function ofAppointments(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $jobs = Job::query()
            ->join('appointments as a', 'a.job_id', '=', 'jobs.id')
            ->whereIn('a.id', $ids)
            ->get(['jobs.*', 'a.id as appointment_id']);
        $found = [];
        foreach ($jobs as $job) {
            $appointmentId = $job->getAttribute('appointment_id');
            if (is_string($appointmentId)) {
                $found[$appointmentId] = $job;
            }
        }

        return $found;
    }
}
