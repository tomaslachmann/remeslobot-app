<?php

namespace App\Domain\Appointments\Calendar;

use App\Domain\Actions\Actor;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\AppointmentDay;
use App\Domain\Calendar\AppointmentState;
use App\Domain\People\PersonSearch;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use UnexpectedValueException;

/**
 * Proběhlé návštěvy (#862): domluvený termín, jehož aspoň jedna část už skončila, se zakázkou
 * a zákazníkem, ve firmě z `CompanyContext::run()` (RLS). Jediné místo, které říká, co návštěva
 * je a jak se filtruje; stojí na něm `list_visits` ({@see WorkerSchedule::visits()}) i druh
 * záznamu šuplíku `visits`. Návštěva je celý termín: vícedenní práce je jedna návštěva.
 *
 * Proběhlá návštěva ještě nemusí být u konce: vícedenní práce proběhla už prvním dnem, ale skončila
 * až poslední částí. Kdo se ptá, jak návštěva dopadla, bere {@see finishedBetween()}.
 *
 * @phpstan-type Visit array{id: string, kind: string, job_id: string, job: string, job_site_address: string|null, customer_person_id: string, customer: string|null, during: TimeRange, parts: list<TimeRange>}
 */
final readonly class PastVisits
{
    /** Sloupce zakázky, ve kterých se návštěva hledá textem. Každý má index z migrace `add_text_search`. */
    private const array JOB_TEXT_COLUMNS = ['jobs.title', 'jobs.job_site_address'];

    /** Začátek návštěvy (první části termínu) jako výraz, podle kterého se návštěvy řadí a stránkují. */
    public const string STARTS_AT = '(select min(lower(d.during)) from appointment_days d where d.appointment_id = appointments.id)';

    /** Konec návštěvy (poslední části termínu) jako výraz: do té doby návštěva neskončila, i když už proběhla. */
    public const string ENDS_AT = '(select max(upper(d.during)) from appointment_days d where d.appointment_id = appointments.id)';

    /**
     * Sloupce, ve kterých se návštěva hledá textem: zakázka a její zákazník z joinu v {@see all()}.
     * Sloupce jména jsou z {@see PersonSearch::COLUMNS}, jen s tabulkou.
     *
     * @return non-empty-list<string>
     */
    public static function textColumns(): array
    {
        return [...self::JOB_TEXT_COLUMNS, ...array_map(fn (string $column) => "persons.{$column}", PersonSearch::COLUMNS)];
    }

    /**
     * Části domluvených termínů, které skončily před `$before`.
     *
     * @return Builder<AppointmentDay>
     */
    public function parts(CarbonImmutable $before): Builder
    {
        return AppointmentDay::query()->where('state', AppointmentState::Agreed->value)->whereRaw('upper(during) <= ?', [$before]);
    }

    /**
     * Návštěvy všech členů firmy, každá i se svými částmi; sloupce zakázky a zákazníka čte
     * {@see visit()}.
     *
     * @return Builder<Appointment>
     */
    public function all(CarbonImmutable $before): Builder
    {
        return Appointment::query()
            ->join('jobs', 'jobs.id', '=', 'appointments.job_id')
            ->join('persons', 'persons.id', '=', 'jobs.customer_person_id')
            ->select(['appointments.*', 'jobs.title as job_title', 'jobs.job_site_address as job_site_address', 'jobs.customer_person_id as customer_person_id', 'persons.display_name as customer_name'])
            ->whereIn('appointments.id', $this->ended($before))
            ->with('days');
    }

    /**
     * Návštěvy, které v období skončily celé: domluvené termíny, jejichž poslední část skončila po `$after`
     * a nejpozději v `$until`, od té, která skončila první. Stejný okamžik bere časovač konce termínu
     * (`EndAppointment`). Bez zakázky a zákazníka; volající si dotaz zúží.
     *
     * @return Builder<Appointment>
     */
    public function finishedBetween(CarbonImmutable $after, CarbonImmutable $until): Builder
    {
        return Appointment::query()
            ->where('appointments.state', AppointmentState::Agreed->value)
            ->whereRaw(self::ENDS_AT.' > ?', [$after])
            ->whereRaw(self::ENDS_AT.' <= ?', [$until])
            ->orderByRaw(self::ENDS_AT)
            ->orderBy('appointments.id');
    }

    /**
     * Návštěvy člena `$workerUserId`.
     *
     * @return Builder<Appointment>
     */
    public function of(string $workerUserId, CarbonImmutable $before): Builder
    {
        return $this->all($before)->where('appointments.worker_user_id', $workerUserId);
    }

    /**
     * Návštěvy toho, za koho se čte: řemeslníka samotného, nebo toho, za koho Bára jedná.
     * TODO(#596): kdo za žádného uživatele nejedná (systém, Bára u zákazníka), nedostane nic;
     * čí návštěvy smí kdo vidět, rozhodnou až role.
     *
     * @return Builder<Appointment>
     */
    public function for(Actor $actor, CarbonImmutable $before): Builder
    {
        return $actor->actsForUser() && $actor->id !== null
            ? $this->of($actor->id, $before)
            : $this->all($before)->whereKey([]);
    }

    /**
     * Zúží návštěvy z {@see all()}, {@see of()} nebo {@see for()} na zákazníka, zakázku a období. Do období
     * návštěva patří, když do něj zasahuje některá její proběhlá část; `$from` je včetně,
     * `$until` vylučující, `null` znamená bez meze.
     *
     * @param  Builder<Appointment>  $visits
     * @param  CarbonImmutable  $before  stejný okamžik jako u `$visits`
     * @return Builder<Appointment>
     */
    public function narrow(Builder $visits, CarbonImmutable $before, ?string $personId = null, ?string $jobId = null, ?CarbonImmutable $from = null, ?CarbonImmutable $until = null): Builder
    {
        if ($personId !== null) {
            $visits->where('jobs.customer_person_id', $personId);
        }
        if ($jobId !== null) {
            $visits->where('appointments.job_id', $jobId);
        }
        if ($from !== null || $until !== null) {
            $inPeriod = $this->ended($before);
            if ($from !== null) {
                $inPeriod->whereRaw('upper(during) > ?', [$from]);
            }
            if ($until !== null) {
                $inPeriod->whereRaw('lower(during) < ?', [$until]);
            }
            $visits->whereIn('appointments.id', $inPeriod);
        }

        return $visits;
    }

    /**
     * Seřadí návštěvy od nejnovější; za řazení, které dotaz už má (shoda textu), se přidá.
     *
     * @param  Builder<Appointment>  $visits
     * @return Builder<Appointment>
     */
    public function newestFirst(Builder $visits): Builder
    {
        return $visits->orderByRaw(self::STARTS_AT.' desc')->orderByDesc('appointments.id');
    }

    /**
     * Návštěva z řádku dotazu {@see all()}: zakázka, zákazník a čas od začátku první části do
     * konce poslední.
     *
     * @return Visit
     */
    public static function visit(Appointment $row): array
    {
        $text = fn (string $column): ?string => is_string($value = $row->getAttribute($column)) ? $value : null;
        $parts = array_values($row->days->map(fn (AppointmentDay $day) => $day->during())->all());
        $first = $parts[0] ?? throw new UnexpectedValueException("Návštěva {$row->id} bez částí.");

        return [
            'id' => $row->id,
            'kind' => $row->kind->value,
            'job_id' => $row->job_id,
            'job' => $text('job_title') ?? throw new UnexpectedValueException("Návštěva {$row->id} bez zakázky."),
            'job_site_address' => $text('job_site_address'),
            'customer_person_id' => $text('customer_person_id') ?? throw new UnexpectedValueException("Návštěva {$row->id} bez zákazníka."),
            'customer' => $text('customer_name'),
            'during' => new TimeRange($first->start, $parts[count($parts) - 1]->end),
            'parts' => $parts,
        ];
    }

    /**
     * ID termínů s částí, která skončila před `$before`, jako poddotaz.
     *
     * @return Builder<AppointmentDay>
     */
    private function ended(CarbonImmutable $before): Builder
    {
        // Bez sloupců `starts_at` a `ends_at`, které model přidává: poddotaz vrací jen ID termínu.
        return $this->parts($before)->withoutGlobalScope('during')->select('appointment_id');
    }
}
