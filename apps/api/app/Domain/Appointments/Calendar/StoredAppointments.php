<?php

namespace App\Domain\Appointments\Calendar;

use App\Domain\Appointments\AppointmentDay;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Calendar\BookedTime;
use App\Domain\Calendar\Sources\AppointmentSource;
use App\Support\Time\TimeRange;
use Illuminate\Database\Eloquent\Builder;

/**
 * Části termínů člena uložené v `appointment_days`, ve firmě z kontextu. Jako zdroj termínů pro
 * kalendář (#26) vrací čekající i domluvené; uvolněné a zrušené kalendář nezajímají. Jediné
 * místo s dotazem „části pracovníka, které se překrývají s časem“.
 */
final readonly class StoredAppointments implements AppointmentSource
{
    public function forWorker(string $workerUserId, TimeRange $range): array
    {
        $states = array_values(array_filter(AppointmentState::cases(), fn (AppointmentState $state) => $state->occupiesTime()));

        return $this->booked($this->overlapping($workerUserId, [$range])->whereIn('state', array_column($states, 'value')));
    }

    /**
     * Jen domluvené části, bez termínů `$except` (přesouvaný termín ani jeho původní neblokují přesun).
     *
     * @param  list<string>  $except
     * @return list<BookedTime>
     */
    public function agreedFor(string $workerUserId, TimeRange $range, array $except = []): array
    {
        return $this->booked($this->overlapping($workerUserId, [$range])
            ->where('state', AppointmentState::Agreed->value)
            ->whereNotIn('appointment_id', $except));
    }

    /**
     * Jiné podržení pracovníka, které čeká na řemeslníka a překrývá se s časem (srážka dvou
     * podržení, rozhodnutí zakladatele 3); nejdřív začínající. Nabídka řemeslníka (čeká na
     * zákazníka) srážkou není: o ní řemeslník rozhodl sám.
     *
     * @param  list<TimeRange>  $ranges
     */
    public function heldOverlapping(string $workerUserId, array $ranges, string $except): ?string
    {
        $day = $this->overlapping($workerUserId, $ranges)
            ->where('state', AppointmentState::AwaitingTradesman->value)
            ->where('appointment_id', '<>', $except)
            ->first();

        return $day?->appointment_id;
    }

    /**
     * @param  list<TimeRange>  $ranges
     * @return Builder<AppointmentDay>
     */
    private function overlapping(string $workerUserId, array $ranges): Builder
    {
        return AppointmentDay::query()
            ->where('worker_user_id', $workerUserId)
            ->where(function (Builder $query) use ($ranges) {
                foreach ($ranges as $range) {
                    $query->orWhereRaw("during && tstzrange(?, ?, '[)')", [$range->start, $range->end]);
                }
            })
            ->orderByRaw('lower(during)');
    }

    /**
     * @param  Builder<AppointmentDay>  $query
     * @return list<BookedTime>
     */
    private function booked(Builder $query): array
    {
        return array_values($query->get()->map(fn (AppointmentDay $day) => new BookedTime($day->during(), AppointmentState::from($day->state)))->all());
    }
}
