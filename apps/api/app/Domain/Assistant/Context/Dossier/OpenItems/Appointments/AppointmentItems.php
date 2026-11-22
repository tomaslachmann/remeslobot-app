<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Appointments;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Side;
use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItemSource;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobLookup;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Termíny, které ještě platí: čekají na jednu ze stran, nebo jsou domluvené, a ještě neskončily.
 * U zakázky její termíny, u člověka termíny jeho otevřených zakázek. Stejná fakta o termínu jako
 * v `get_job_status` ({@see Appointment::facts()}) a zakázka, ke které patří. Termín, který na někoho čeká,
 * nese navíc, na koho (`waiting_for`), do kdy (`confirm_by`) a jestli už lhůtu jednou prodloužili (`hold_extended`):
 * podle toho se myšlení rozhodne, jestli a kdy připomenout (#231).
 *
 * @phpstan-import-type Focus from DossierSubject
 */
final readonly class AppointmentItems implements OpenItemSource
{
    public const string NAME = 'appointments';

    public function __construct(private JobLookup $jobs) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $now, int $limit): array
    {
        $jobIds = $this->jobsOf($focus);
        if ($jobIds === []) {
            return [];
        }
        $timezone = Company::current()->timezone;
        $standing = array_values(array_filter(AppointmentState::cases(), fn (AppointmentState $state) => $state->occupiesTime()));

        return array_values(Appointment::query()
            ->whereIn('job_id', $jobIds)
            ->whereIn('state', array_map(fn (AppointmentState $state) => $state->value, $standing))
            ->whereHas('days', fn (Builder $days) => $days->whereRaw('upper(during) > ?::timestamptz', [$now->toIso8601ZuluString('microsecond')]))
            ->orderBy('created_at')->orderBy('id')
            ->limit($limit)
            ->get()
            ->map(fn (Appointment $appointment) => [...$appointment->facts($timezone), ...self::waiting($appointment, $timezone), 'job_id' => $appointment->job_id])
            ->all());
    }

    /**
     * Na koho a do kdy termín čeká; domluvený termín nic z toho nemá.
     *
     * @return array<string, string|bool>
     */
    private static function waiting(Appointment $appointment, Timezone $timezone): array
    {
        $side = array_values(array_filter(Side::cases(), fn (Side $side) => $side->awaiting() === $appointment->state))[0] ?? null;
        if ($side === null) {
            return [];
        }

        return [
            'waiting_for' => $side->value,
            // Čekající termín lhůtu má vždy (`appointments_hold_check`); podmínka je jen pro typ sloupce.
            ...($appointment->hold_expires_at === null ? [] : ['confirm_by' => IsoTimeRange::instantIn($appointment->hold_expires_at, $timezone)]),
            'hold_extended' => $appointment->hold_extended_at !== null,
        ];
    }

    /**
     * Zakázky ohniska složky: u zakázky ta jedna, u člověka jeho otevřené zakázky, jinak žádné. Sdílí ji část termínů
     * i postřehy o změnách termínů.
     *
     * @param  Focus  $focus
     * @return list<string>
     */
    public function jobsOf(array $focus): array
    {
        return $focus['job_id'] !== null ? [$focus['job_id']] : $this->openJobsOf($focus['person_id']);
    }

    /** @return list<string> otevřené zakázky člověka; bez člověka žádné */
    private function openJobsOf(?string $personId): array
    {
        return $personId === null ? [] : array_map(fn (Job $job) => $job->id, $this->jobs->forPerson($personId));
    }
}
