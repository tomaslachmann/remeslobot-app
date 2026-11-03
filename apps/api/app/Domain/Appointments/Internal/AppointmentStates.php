<?php

namespace App\Domain\Appointments\Internal;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\EndReason;
use App\Domain\Appointments\Events\AppointmentCancelled;
use App\Domain\Appointments\Events\TransitionEvent;
use App\Domain\Appointments\Lifecycle\Transition;
use App\Domain\Appointments\Timers\AppointmentTimers;
use App\Domain\Calendar\AppointmentState;

/**
 * Přechody termínu do domluveného, uvolněného a zrušeného stavu podle automatu. Potvrzený
 * přesun v téže transakci nahradí původní domluvený termín (upřesnění ADR 0038 z #27): jinak by
 * EXCLUDE přesun na překrývající se čas nepustil a mezi dvěma transakcemi by platily oba.
 */
final class AppointmentStates
{
    /**
     * Přechod s událostí z řádku automatu. Návrh nového času sem nepatří (zapisuje ho
     * {@see AppointmentRecords}); automat ho do domluveného, uvolněného ani zrušeného stavu nevede.
     *
     * @return array{appointment_id: string, state: string, version: int}
     */
    public static function apply(ActionContext $context, Appointment $appointment, Transition $transition): array
    {
        $superseded = $transition->to === AppointmentState::Agreed ? self::supersede($context, $appointment) : null;
        self::change($appointment, $transition->to, $transition->endReason);
        if ($transition->event !== null) {
            /** @var TransitionEvent $event */
            $event = app($transition->event);
            $context->record($transition->event, $appointment->id, $event->payloadOf($appointment, $superseded));
        }

        return ['appointment_id' => $appointment->id, 'state' => $appointment->state->value, 'version' => $appointment->version];
    }

    /** Domluvený původní termín přesunu skončí jako nahrazený; jiný stav původního nechá být. */
    private static function supersede(ActionContext $context, Appointment $appointment): ?string
    {
        if ($appointment->replaces_appointment_id === null) {
            return null;
        }
        // Zámky v pořadí přesun → původní; nic nezamyká obráceně, takže deadlock nehrozí.
        $original = LockedAggregate::find(Appointment::class, $appointment->replaces_appointment_id);
        if ($original->state !== AppointmentState::Agreed) {
            return null;
        }
        self::change($original, AppointmentState::Cancelled, EndReason::Superseded);
        $context->record(AppointmentCancelled::class, $original->id, (new AppointmentCancelled)->payloadOf($original, null));

        return $original->id;
    }

    private static function change(Appointment $appointment, AppointmentState $state, ?EndReason $reason): void
    {
        $appointment->fill(['state' => $state, 'end_reason' => $reason]);
        AppointmentRecords::schedule($appointment, app(AppointmentTimers::class)->startingIn($state));
        AggregateVersion::advance($appointment, $appointment->version);
        AppointmentRecords::guarded(fn () => $appointment->save());
    }
}
