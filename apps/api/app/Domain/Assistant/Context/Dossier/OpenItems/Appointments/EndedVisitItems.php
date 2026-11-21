<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Appointments;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Timers\EndAppointment\EndAppointment;
use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItemSource;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use Carbon\CarbonImmutable;

/**
 * Návštěvy, které dnes skončily (#76, rytmus dne „po návštěvě“): domluvené termíny subjektu, jejichž poslední
 * část už je za námi. Platné termíny ({@see AppointmentItems}) je po konci pouštějí, takže bez téhle části by Bára
 * po podnětu `appointment.ended` ({@see EndAppointment}) nevěděla, že řemeslník právě od zákazníka odjel.
 *
 * „Dnes“ je den v pásmu firmy (rozhodnutí u #76: do konce dne): tah, který stráže pustí později, návštěvu pořád
 * uvidí; zítra už ne, tu má večerní porada. Stejná fakta o termínu jako jinde ({@see Appointment::facts()})
 * a druh (zaměření, práce), ať se Bára zeptá na to, co po takové návštěvě dává smysl.
 */
final readonly class EndedVisitItems implements OpenItemSource
{
    public const string NAME = 'visits_ended_today';

    private const string LAST_END = '(select max(upper(during)) from appointment_days where appointment_days.appointment_id = appointments.id)';

    public function __construct(private SubjectJobs $jobs) {}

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
        $dayStart = $timezone->days($today, $today)->start;

        return array_values(Appointment::query()
            ->whereIn('job_id', $jobIds)
            ->where('state', AppointmentState::Agreed->value)
            ->whereRaw(self::LAST_END.' > ?::timestamptz', [$dayStart->toIso8601ZuluString('microsecond')])
            ->whereRaw(self::LAST_END.' <= ?::timestamptz', [$now->toIso8601ZuluString('microsecond')])
            ->orderByRaw(self::LAST_END)->orderBy('id')
            ->limit($limit)
            ->get()
            ->map(fn (Appointment $appointment) => [...$appointment->facts($timezone), 'kind' => $appointment->kind->value, 'job_id' => $appointment->job_id])
            ->all());
    }
}
