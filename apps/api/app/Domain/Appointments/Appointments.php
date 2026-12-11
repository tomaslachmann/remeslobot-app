<?php

namespace App\Domain\Appointments;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Appointments\Actions\CancelAppointment;
use App\Domain\Appointments\Actions\ConfirmAppointment;
use App\Domain\Appointments\Actions\DeclineAppointment;
use App\Domain\Appointments\Actions\ExtendAppointmentHold;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Appointments\Actions\ProposeAppointmentTime;
use App\Domain\Appointments\Actions\RecordAgreedAppointment;
use App\Domain\Appointments\Actions\ReleaseAppointment;
use App\Domain\Calendar\AppointmentKind;
use App\Support\Time\TimeRange;

/**
 * Termíny (CONTEXT: Termín): každý příkaz jako akce přes `Actions::run` s klíčem idempotence
 * (od telefonu, odkazu nebo tahu parťáka). Co aktér smí, rozhodnou pevné hranice, modul aktéra
 * a stavový automat; lhůty a připomínky pouští plánovač (`appointments:timers`).
 */
final readonly class Appointments
{
    public function __construct(private Actions $actions) {}

    /** @param list<TimeRange> $during */
    public function hold(Actor $actor, string $jobId, string $workerUserId, AppointmentKind $kind, array $during, string $idempotencyKey): Result
    {
        return $this->actions->run($actor, new HoldAppointment($jobId, $workerUserId, $kind, $during), $idempotencyKey);
    }

    /**
     * Termín domluvený mimo aplikaci rovnou jako domluvený; čas smí být i minulý (zpětný zápis řemeslníka, seedy).
     *
     * @param  list<TimeRange>  $during
     */
    public function recordAgreed(Actor $actor, string $jobId, AppointmentKind $kind, array $during, string $idempotencyKey): Result
    {
        return $this->actions->run($actor, new RecordAgreedAppointment($jobId, $kind, $during), $idempotencyKey);
    }

    public function confirm(Actor $actor, string $appointmentId, string $idempotencyKey, ?int $expectedVersion = null): Result
    {
        return $this->actions->run($actor, new ConfirmAppointment($appointmentId, $expectedVersion), $idempotencyKey);
    }

    /** @param list<TimeRange> $during */
    public function propose(Actor $actor, string $appointmentId, array $during, string $idempotencyKey, ?int $expectedVersion = null): Result
    {
        return $this->actions->run($actor, new ProposeAppointmentTime($appointmentId, $during, $expectedVersion), $idempotencyKey);
    }

    public function decline(Actor $actor, string $appointmentId, string $idempotencyKey, ?int $expectedVersion = null): Result
    {
        return $this->actions->run($actor, new DeclineAppointment($appointmentId, $expectedVersion), $idempotencyKey);
    }

    public function release(Actor $actor, string $appointmentId, string $idempotencyKey, ?int $expectedVersion = null): Result
    {
        return $this->actions->run($actor, new ReleaseAppointment($appointmentId, $expectedVersion), $idempotencyKey);
    }

    /** Odpověď „Ještě počkat“: lhůta termínu čekajícího na zákazníka se jednou prodlouží. */
    public function extend(Actor $actor, string $appointmentId, string $idempotencyKey, ?int $expectedVersion = null): Result
    {
        return $this->actions->run($actor, new ExtendAppointmentHold($appointmentId, $expectedVersion), $idempotencyKey);
    }

    public function cancel(Actor $actor, string $appointmentId, string $idempotencyKey, ?int $expectedVersion = null): Result
    {
        return $this->actions->run($actor, new CancelAppointment($appointmentId, $expectedVersion), $idempotencyKey);
    }
}
