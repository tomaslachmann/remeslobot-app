<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Company;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\AppointmentDay;
use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItemSource;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Dnešní a zítřejší termíny celé firmy pro poradu (#263): ty, které platí (čekají na jednu ze stran, nebo jsou
 * domluvené), od nejbližšího. Dny se berou podle pásma firmy. Stejná fakta o termínu jako u termínů zakázky
 * ({@see Appointment::facts()}). Jen složka firmy (`company_wide`).
 */
final readonly class CompanyAppointmentItems implements OpenItemSource
{
    public const string NAME = 'appointments_today_and_tomorrow';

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

        return array_values(Appointment::query()
            ->whereIn('state', $standing)
            ->whereHas('days', fn (Builder $days) => $days->whereRaw("during && tstzrange(?, ?, '[)')", [$range->start->toIso8601ZuluString('microsecond'), $range->end->toIso8601ZuluString('microsecond')]))
            ->orderBy(
                AppointmentDay::query()->selectRaw('min(lower(during))')->whereColumn('appointment_id', 'appointments.id'),
            )
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->map(fn (Appointment $appointment) => [...$appointment->facts($timezone), 'job_id' => $appointment->job_id])
            ->all());
    }
}
