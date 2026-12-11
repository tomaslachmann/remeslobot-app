<?php

namespace App\Domain\Appointments\Internal;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\AppointmentDay;
use App\Domain\Appointments\Booking\AppointmentTimes;
use App\Domain\Appointments\Booking\CollisionGuard;
use App\Domain\Appointments\Events\AppointmentRequested;
use App\Domain\Appointments\Proposer;
use App\Domain\Appointments\Timers\AppointmentTimers;
use App\Domain\Appointments\Timers\Timer;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Jobs\Job;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Zápisy do agregátu termínu, společné pro akce modulu: nový čas (nový termín, nebo nový čas
 * čekajícího termínu), části a časovače. Každý zápis zaznamená svou událost; překryv
 * s domluveným termínem odmítne databáze ({@see self::guarded()}).
 */
final class AppointmentRecords
{
    /**
     * Nový termín ve stavu `$state`: u podržení a nabídky čeká na druhou stranu navrhujícího,
     * u přesunu domluveného termínu na stranu z přechodu automatu (review #348, kolo 2, B1). Lhůta přesunu má strop
     * i začátkem původního termínu (rozhodnutí orchestrátora k review #1920): přesun termínu, který už začal, nikdo
     * nepotvrdí a po vypršení zůstává původní termín domluvený.
     *
     * @return array{Appointment, ?string} termín a jiný čekající termín, o jehož srážce s ním
     *                                     rozhodne řemeslník otázkou ({@see CollisionGuard::collision()})
     *
     * @throws Rejection
     */
    public static function create(
        ActionContext $context,
        Job $job,
        string $workerUserId,
        AppointmentKind $kind,
        Proposer $proposer,
        AppointmentState $state,
        AppointmentTimes $times,
        CarbonImmutable $deadline,
        ?Appointment $replaced = null,
    ): array {
        $appointment = new Appointment([
            'id' => (string) Str::uuid7(),
            'job_id' => $job->id,
            'worker_user_id' => $workerUserId,
            'kind' => $kind,
            'state' => $state,
            'proposed_by' => $proposer,
            'hold_expires_at' => $times->expiry(min($deadline, $replaced?->parts()[0]->start ?? $deadline)),
            'replaces_appointment_id' => $replaced?->id,
            'version' => 1,
        ]);
        self::schedule($appointment, app(AppointmentTimers::class)->startingIn($state));
        self::guarded(fn () => $appointment->save());

        return [$appointment, self::requested($context, $appointment, $times, true)];
    }

    /**
     * Čekající termín dostane nový čas a čeká na druhou stranu; lhůta a časovače začínají znovu.
     *
     * @throws Rejection
     */
    public static function move(ActionContext $context, Appointment $appointment, Proposer $proposer, AppointmentTimes $times, AppointmentState $state, CarbonImmutable $deadline): void
    {
        AppointmentDay::query()->where('appointment_id', $appointment->id)->delete();
        $appointment->fill([
            'state' => $state,
            'proposed_by' => $proposer,
            'hold_expires_at' => $times->expiry($deadline),
            'hold_extended_at' => null,
            'reminded_at' => null,
            'escalated_at' => null,
        ]);
        self::schedule($appointment, app(AppointmentTimers::class)->startingIn($state));
        AggregateVersion::advance($appointment, $appointment->version);
        self::guarded(fn () => $appointment->save());
        self::requested($context, $appointment, $times, false);
    }

    /** Naplánuje časovač (nebo žádný); uloží volající. */
    public static function schedule(Appointment $appointment, ?Timer $timer): void
    {
        $at = $timer?->dueAt($appointment);
        $appointment->fill(['timer' => $timer?->name(), 'timer_at' => $at === null ? null : max($at, CarbonImmutable::now())]);
    }

    /**
     * Zápis, který může narazit na domluvený termín (EXCLUDE nebo hlídač částí v databázi):
     * chybu `exclusion_violation` vrátí jako odmítnutí. Transakce akce se pak celá vrátí.
     *
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     *
     * @throws Rejection
     *
     * @param-immediately-invoked-callable $write
     */
    public static function guarded(Closure $write): mixed
    {
        try {
            return $write();
        } catch (QueryException $e) {
            if ($e->getCode() === '23P01') {
                throw new Rejection('time_taken', 'Ten čas už je domluvený jinému termínu.');
            }

            throw $e;
        }
    }

    /**
     * @param  bool  $initial  nový termín (`true`), nebo nový čas čekajícího termínu
     * @return string|null jiný čekající termín, se kterým se nový čas sráží
     *
     * @throws Rejection
     */
    private static function requested(ActionContext $context, Appointment $appointment, AppointmentTimes $times, bool $initial): ?string
    {
        foreach ($times->days as [$range, $date]) {
            self::guarded(fn () => DB::insert(
                "insert into appointment_days (id, company_id, appointment_id, worker_user_id, local_date, state, during, created_at, updated_at)
                 values (?, ?, ?, ?, ?, ?, tstzrange(?, ?, '[)'), now(), now())",
                [(string) Str::uuid7(), $context->companyId(), $appointment->id, $appointment->worker_user_id, (string) $date, $appointment->state->value, $range->start, $range->end],
            ));
        }

        // Čte se až po zápisu částí: zámek pracovníka z hlídače částí drží do konce transakce,
        // takže souběžné podržení stejného času uvidí to první.
        $collision = app(CollisionGuard::class)->collision($context->actor, $appointment, $times->ranges());
        $context->record(AppointmentRequested::class, $appointment->id, [
            'job_id' => $appointment->job_id,
            'worker_user_id' => $appointment->worker_user_id,
            'kind' => $appointment->kind->value,
            'state' => $appointment->state->value,
            'initial' => $initial,
            'version' => $appointment->version,
            'replaces_appointment_id' => $appointment->replaces_appointment_id,
            'collides_with_appointment_id' => $collision,
        ]);

        return $collision;
    }
}
