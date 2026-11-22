<?php

namespace App\Domain\Appointments\Calendar;

use App\Domain\Appointments\AppointmentDay;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Calendar\BookedTime;
use App\Domain\Calendar\Sources\AppointmentSource;
use App\Support\Time\TimeRange;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Části termínů člena uložené v `appointment_days`, ve firmě z kontextu. Jako zdroj termínů pro
 * kalendář (#26) vrací čekající i domluvené; uvolněné a zrušené kalendář nezajímají. Jediné
 * místo s dotazem „části pracovníka, které se překrývají s časem“.
 */
final readonly class StoredAppointments implements AppointmentSource
{
    public function forWorker(string $workerUserId, TimeRange $range): array
    {
        return $this->forWorkerExcept($workerUserId, $range, []);
    }

    /**
     * Čekající i domluvené části jako {@see self::forWorker()}, bez termínů `$except` (termín, který
     * se právě nabízí tomuhle zákazníkovi, svůj čas neblokuje; {@see OccupyingAppointments}).
     *
     * @param  list<string>  $except
     * @return list<BookedTime>
     */
    public function forWorkerExcept(string $workerUserId, TimeRange $range, array $except): array
    {
        return $this->booked($this->occupyingQuery($workerUserId, $range)->whereNotIn('appointment_id', $except));
    }

    /**
     * Části termínů člena, které drží čas (čekající i domluvené) a překrývají se s `$range`,
     * v pořadí začátku; pro kalendář, jak ho čte parťák řemeslníkovi (#219).
     *
     * @return list<AppointmentDay>
     */
    public function occupying(string $workerUserId, TimeRange $range): array
    {
        return array_values($this->occupyingQuery($workerUserId, $range)->get()->all());
    }

    /** @return Builder<AppointmentDay> */
    private function occupyingQuery(string $workerUserId, TimeRange $range): Builder
    {
        $states = array_values(array_filter(AppointmentState::cases(), fn (AppointmentState $state) => $state->occupiesTime()));

        return $this->overlapping($workerUserId, [$range])->whereIn('state', array_column($states, 'value'));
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
     * Všechna podržení pracovníka čekající na řemeslníka, která se s časem překrývají, bez `$except`;
     * v pořadí začátku.
     *
     * @param  list<TimeRange>  $ranges
     * @param  list<string>  $except
     * @return list<string>
     */
    public function heldIn(string $workerUserId, array $ranges, array $except): array
    {
        return $this->inStates($workerUserId, $ranges, $except, [AppointmentState::AwaitingTradesman]);
    }

    /**
     * Všechny čekající termíny pracovníka, které se s časem překrývají, bez `$except`: podržení
     * (čeká na řemeslníka) i nabídky a přesuny (čekají na zákazníka); v pořadí začátku.
     *
     * @param  list<TimeRange>  $ranges
     * @param  list<string>  $except
     * @return list<string>
     */
    public function pendingIn(string $workerUserId, array $ranges, array $except): array
    {
        return $this->inStates($workerUserId, $ranges, $except, [AppointmentState::AwaitingTradesman, AppointmentState::AwaitingCustomer]);
    }

    /**
     * Jiné čekající termíny téhož pracovníka, se kterými se čekající termíny `$appointmentIds` teď kryjí (aspoň
     * jednou částí), jedním dotazem pro všechny; v pořadí začátku. Termín, který nečeká, ve výsledku není.
     *
     * @param  list<string>  $appointmentIds
     * @return array<string, list<string>> podle ID termínu
     */
    public function pendingOverlaps(array $appointmentIds): array
    {
        if ($appointmentIds === []) {
            return [];
        }
        $states = [AppointmentState::AwaitingTradesman->value, AppointmentState::AwaitingCustomer->value];
        $rows = DB::table('appointment_days as own')
            ->join('appointment_days as other', function (JoinClause $join) {
                $join->on('other.company_id', '=', 'own.company_id')
                    ->on('other.worker_user_id', '=', 'own.worker_user_id')
                    ->on('other.appointment_id', '<>', 'own.appointment_id')
                    ->whereRaw('other.during && own.during');
            })
            ->whereIn('own.appointment_id', $appointmentIds)
            ->whereIn('own.state', $states)
            ->whereIn('other.state', $states)
            ->groupBy('own.appointment_id', 'other.appointment_id')
            ->orderByRaw('min(lower(other.during))')
            ->get(['own.appointment_id as own', 'other.appointment_id as other']);

        $overlaps = [];
        foreach ($rows as $row) {
            /** @var object{own: string, other: string} $row */
            $overlaps[$row->own][] = $row->other;
        }

        return $overlaps;
    }

    /**
     * @param  list<TimeRange>  $ranges
     * @param  list<string>  $except
     * @param  list<AppointmentState>  $states
     * @return list<string>
     */
    private function inStates(string $workerUserId, array $ranges, array $except, array $states): array
    {
        if ($ranges === []) {
            return [];
        }

        /** @var list<string> */
        return $this->overlapping($workerUserId, $ranges)
            ->whereIn('state', array_column($states, 'value'))
            ->whereNotIn('appointment_id', $except)
            ->pluck('appointment_id')->unique()->values()->all();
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
