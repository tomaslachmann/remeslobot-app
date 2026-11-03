<?php

namespace App\Domain\Appointments\Calendar;

use App\Domain\Appointments\AppointmentDay;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Calendar\BookedTime;
use App\Domain\Calendar\Sources\AppointmentSource;
use App\Support\Time\TimeRange;
use Illuminate\Database\Eloquent\Builder;

/**
 * Zdroj termínů pro kalendář (#26): části termínů člena, které zasahují do rozsahu, ve firmě
 * z kontextu. Čekající i domluvené; uvolněné a zrušené kalendář nezajímají.
 */
final readonly class StoredAppointments implements AppointmentSource
{
    public function forWorker(string $workerUserId, TimeRange $range): array
    {
        $states = array_values(array_filter(AppointmentState::cases(), fn (AppointmentState $state) => $state->occupiesTime()));

        return $this->booked($this->overlapping($workerUserId, $range)->whereIn('state', array_column($states, 'value')));
    }

    /**
     * Jen domluvené části, bez termínu `$except` (přesouvaný termín neblokuje svůj přesun).
     *
     * @return list<BookedTime>
     */
    public function agreedFor(string $workerUserId, TimeRange $range, ?string $except = null): array
    {
        $query = $this->overlapping($workerUserId, $range)->where('state', AppointmentState::Agreed->value);

        return $this->booked($except === null ? $query : $query->where('appointment_id', '<>', $except));
    }

    /** @return Builder<AppointmentDay> */
    private function overlapping(string $workerUserId, TimeRange $range): Builder
    {
        return AppointmentDay::query()
            ->where('worker_user_id', $workerUserId)
            ->whereRaw("during && tstzrange(?, ?, '[)')", [$range->start, $range->end])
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
