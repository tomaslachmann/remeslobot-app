<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Appointments;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Calendar\PastVisits;
use App\Domain\Appointments\Timers\EndAppointment\EndAppointment;
use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItemSource;
use App\Domain\Company\Company;
use Carbon\CarbonImmutable;

/**
 * Návštěvy, které dnes skončily (#76, rytmus dne „po návštěvě“): domluvené termíny subjektu, jejichž poslední
 * část už je za námi ({@see PastVisits::finishedBetween()}; co je návštěva a kdy skončila, říká jen modul termínů).
 * Platné termíny ({@see AppointmentItems}) je po konci pouštějí, takže bez téhle části by Bára po podnětu
 * `appointment.ended` ({@see EndAppointment}) nevěděla, že čas návštěvy právě uplynul.
 *
 * „Dnes“ je den v pásmu firmy (rozhodnutí u #76: do konce dne): tah, který stráže pustí později, návštěvu pořád
 * uvidí. Okraj, který z toho plyne a tahle část ho nedrží: termín končící po 23:50 má podnět až po půlnoci
 * a tah, který stráže odloží na další den, taky; ve složce už návštěva není. Zbývá na večerní a ranní poradě.
 *
 * TODO(#76): co řemeslník o návštěvě nadiktoval ve vlastním rozhovoru, složka místnosti neukáže (tah běží nad jiným
 *   subjektem), takže se Bára může zeptat na něco, co už slyšela; dořeší část 2 s večerní uzávěrkou.
 *
 * Stejná fakta o termínu jako jinde ({@see Appointment::facts()}) a druh (zaměření, práce), ať se Bára zeptá na to,
 * co po takové návštěvě dává smysl.
 */
final readonly class EndedVisitItems implements OpenItemSource
{
    public const string NAME = 'visits_ended_today';

    public function __construct(private SubjectJobs $jobs, private PastVisits $visits) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $now, int $limit): array
    {
        $jobIds = $this->jobs->ids($focus);
        if ($jobIds === []) {
            return [];
        }
        $timezone = Company::current()->timezone;
        $today = $timezone->localDate($now);

        return array_values($this->visits->finishedBetween($timezone->days($today, $today)->start, $now)
            ->whereIn('appointments.job_id', $jobIds)
            ->limit($limit)
            ->get()
            ->map(fn (Appointment $appointment) => [...$appointment->facts($timezone), 'kind' => $appointment->kind->value, 'job_id' => $appointment->job_id])
            ->all());
    }
}
