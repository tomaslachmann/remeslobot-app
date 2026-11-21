<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Appointments;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Booking\LostHolds;
use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItemSource;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobLookup;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Termíny, které ještě platí: čekají na jednu ze stran, nebo jsou domluvené, a ještě neskončily.
 * U zakázky její termíny, u člověka termíny jeho otevřených zakázek. Stejná fakta o termínu jako
 * v `get_job_status` ({@see Appointment::facts()}) a zakázka, ke které patří.
 *
 * Čekající termín, který se kryje s jiným čekajícím termínem pracovníka (srážka dvou zákazníků, #352), nese
 * v `collides_with` ta druhá fakta i s jejich zakázkou, i když patří jinému zákazníkovi: bez nich myšlení
 * řešení nenavrhne (`propose_collision_resolution`). Bez srážky pole chybí. Volné časy si myšlení najde
 * v kalendáři nástroji (`get_day_schedule`, `get_week_schedule`).
 */
final readonly class AppointmentItems implements OpenItemSource
{
    public const string NAME = 'appointments';

    public function __construct(private JobLookup $jobs, private LostHolds $lostHolds) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $now, int $limit): array
    {
        $jobIds = $focus['job_id'] !== null ? [$focus['job_id']] : $this->openJobsOf($focus['person_id']);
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
            ->map(function (Appointment $appointment) use ($timezone): array {
                $collisions = $appointment->state === AppointmentState::Agreed ? [] : $this->lostHolds->pendingAgainst($appointment);

                return [...self::item($appointment, $timezone), ...($collisions === [] ? [] : ['collides_with' => array_map(
                    fn (Appointment $other) => self::item($other, $timezone),
                    array_values(Appointment::query()->whereIn('id', $collisions)->orderBy('created_at')->orderBy('id')->get()->all()),
                )])];
            })
            ->all());
    }

    /** @return array{id: string, state: string, parts: list<array{starts_at: string, ends_at: string}>, job_id: string} */
    private static function item(Appointment $appointment, Timezone $timezone): array
    {
        return [...$appointment->facts($timezone), 'job_id' => $appointment->job_id];
    }

    /** @return list<string> otevřené zakázky člověka; bez člověka žádné */
    private function openJobsOf(?string $personId): array
    {
        return $personId === null ? [] : array_map(fn (Job $job) => $job->id, $this->jobs->forPerson($personId));
    }
}
