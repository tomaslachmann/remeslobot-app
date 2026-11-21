<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Company;

use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItemSource;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Domain\Jobs\Job;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Dnešní a zítřejší termíny celé firmy pro poradu (#263): ty, které platí (čekají na jednu ze stran, nebo jsou
 * domluvené), od nejbližšího. Dny se berou podle pásma firmy. Stejná fakta o termínu jako u termínů zakázky
 * ({@see Appointment::facts()}) a zakázka tvarem řádku zakázky ({@see CompanyJobRows}): zákazník, název a jestli má adresu, i když zakázka není
 * mezi prvními ve složce. Jen složka firmy (`company_wide`).
 */
final readonly class CompanyAppointmentItems implements OpenItemSource
{
    public const string NAME = 'appointments_today_and_tomorrow';

    public function __construct(private CompanyJobRows $rows) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $now, int $limit): array
    {
        if (! isset($focus['company_wide'])) {
            return [];
        }
        $timezone = Company::current()->timezone;
        $today = $timezone->localDate($now);
        $range = $timezone->days($today, $today->next());
        $standing = array_map(
            fn (AppointmentState $state) => $state->value,
            array_values(array_filter(AppointmentState::cases(), fn (AppointmentState $state) => $state->occupiesTime())),
        );

        $appointments = Appointment::query()
            ->whereIn('state', $standing)
            ->whereHas('days', fn (Builder $days) => $days->whereRaw("during && tstzrange(?, ?, '[)')", [$range->start->toIso8601ZuluString('microsecond'), $range->end->toIso8601ZuluString('microsecond')]))
            ->orderByRaw('(select min(lower(during)) from appointment_days where appointment_days.appointment_id = appointments.id)')
            ->orderBy('id')
            ->limit($limit)
            ->get();
        $jobs = Job::query()->whereIn('id', $appointments->pluck('job_id')->unique()->all())->get()->all();
        $rows = $this->rows->of(array_values($jobs), $now);

        return array_values($appointments->map(fn (Appointment $appointment) => [
            ...$appointment->facts($timezone),
            'job_details' => $rows[$appointment->job_id] ?? ['id' => $appointment->job_id],
        ])->all());
    }
}
