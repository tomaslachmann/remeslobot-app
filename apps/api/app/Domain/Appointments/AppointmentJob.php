<?php

namespace App\Domain\Appointments;

use App\Domain\Jobs\Job;

/**
 * Zakázka, ke které termín patří (`appointments.job_id`), ve firmě z `CompanyContext::run()` (RLS):
 * pro místa, která u termínu potřebují celou zakázku, ne jen její název z části termínu.
 */
final class AppointmentJob
{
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
