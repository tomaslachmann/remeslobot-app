<?php

namespace App\Domain\Appointments\Internal;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Actions\AcceptOfferedTime;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\EndReason;
use App\Domain\Appointments\Events\AppointmentCancelled;
use App\Domain\Appointments\Events\TransitionEvent;
use App\Domain\Appointments\Lifecycle\Command;
use App\Domain\Appointments\Lifecycle\Lifecycle;
use App\Domain\Appointments\Lifecycle\Transition;
use App\Domain\Appointments\Parties\Parties;
use App\Domain\Appointments\Proposer;
use App\Domain\Appointments\Side;
use App\Domain\Appointments\Timers\AppointmentTimers;
use App\Domain\Appointments\Timers\Timer;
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
     *
     * @throws Rejection
     */
    public static function apply(ActionContext $context, Appointment $appointment, Transition $transition): array
    {
        // Jediný průchod všech cest do domluveného (#753): strana aktéra z jeho modulu, ne ze
        // strany, kterou volající do přechodu dal. Parťák bez povolení oblasti stranu nemá.
        Lifecycle::requireConfirmingSide($transition, app(Parties::class)->of($context->actor)->side($context->actor));

        return self::enter($context, $appointment, $transition);
    }

    /**
     * Úzká výjimka z „parťák bez povolení oblasti termín nedomluví“ (#1083, zakladatel 15. 11. 2026: „Odpovědí
     * v rozhovoru (Recommended)“): zákazník v rozhovoru jasně řekl ano času, který řemeslník sám schválil, a parťák
     * termín potvrdí za stranu zákazníka. Jestli zákazník souhlasil, posoudil model (ADR 0041); kód hlídá hranici:
     * jen aktér na straně zákazníka ({@see Actor::actsForCustomer()}), jen termín čekající na zákazníka a jen čas,
     * který navrhl řemeslník (`proposed_by`). Podržení čekající na řemeslníka ani čas, který navrhl parťák v rozhovoru (i za
     * řemeslníka s povolením oblasti), takhle domluvit nejde. Jediná cesta do domluveného, kde stranu neurčuje
     * modul aktéra; volá ji jen {@see AcceptOfferedTime}.
     *
     * Parťák jedná jen pod stropem brány s rozsahem zákazníka (`scoped`): rozsah zákazníka rozhovoru hlídá strop, akce
     * sama zákazníka nezná, takže parťák bez stropu (konzument) nebo pod stropem bez rozsahu (schválený odložený příkaz,
     * {@see VerdictCeiling::explicit()}) by potvrdil čas kteréhokoli zákazníka firmy (review #1089 L2, kolo 2 L1).
     * Zákazník přes odkaz jedná sám za sebe.
     *
     * TODO(#58): s povolením oblasti zapíše parťák za uživatele (`Actor::assistantFor`) čas, který vybral sám, jako
     * `Proposer::Tradesman`; až povolení přijdou, rozlišit, kdo čas vybral, ať ho tudy nejde potvrdit.
     *
     * @return array{appointment_id: string, state: string, version: int}
     *
     * @throws Rejection
     */
    public static function acceptOffer(ActionContext $context, Appointment $appointment): array
    {
        $transition = Lifecycle::transition(Command::Confirm, $appointment->state, Side::Customer);
        $actor = $context->actor;
        $bound = $actor->ceiling?->scoped === true || $actor->kind === ActorKind::CustomerLink;
        if (! $actor->actsForCustomer() || ! $bound || $appointment->proposed_by !== Proposer::Tradesman) {
            throw new Rejection(AcceptOfferedTime::NOT_OFFERED, 'Za zákazníka jde potvrdit jen čas, který řemeslník sám schválil.');
        }

        return self::enter($context, $appointment, $transition);
    }

    /**
     * @return array{appointment_id: string, state: string, version: int}
     *
     * @throws Rejection
     */
    private static function enter(ActionContext $context, Appointment $appointment, Transition $transition): array
    {
        $superseded = $transition->to === AppointmentState::Agreed ? self::supersede($context, $appointment) : null;
        $timers = app(AppointmentTimers::class);
        self::change($appointment, $transition->to, $transition->endReason, $transition->timer !== null ? $timers->get($transition->timer) : $timers->startingIn($transition->to));
        if ($transition->event !== null) {
            /** @var TransitionEvent $event */
            $event = app($transition->event);
            $context->record($transition->event, $appointment->id, $event->payloadOf($appointment, $superseded));
        }

        return ['appointment_id' => $appointment->id, 'state' => $appointment->state->value, 'version' => $appointment->version];
    }

    /**
     * Domluvený původní termín přesunu skončí jako nahrazený. Původní, který mezitím zrušili,
     * přesun nenahradí: přesun se uvolní s ním (zakladatel 3. 11. 2026, bod 2), potvrzení se odmítne.
     *
     * @throws Rejection
     */
    private static function supersede(ActionContext $context, Appointment $appointment): ?string
    {
        if ($appointment->replaces_appointment_id === null) {
            return null;
        }
        // Zámky v pořadí přesun → původní; nic nezamyká obráceně, takže deadlock nehrozí.
        $original = LockedAggregate::find(Appointment::class, $appointment->replaces_appointment_id);
        if ($original->state !== AppointmentState::Agreed) {
            throw new Rejection('original_cancelled', 'Původní termín mezitím zrušili, přesun s ním skončil.');
        }
        self::change($original, AppointmentState::Cancelled, EndReason::Superseded, null);
        $context->record(AppointmentCancelled::class, $original->id, (new AppointmentCancelled)->payloadOf($original, null));

        return $original->id;
    }

    /** @throws Rejection */
    private static function change(Appointment $appointment, AppointmentState $state, ?EndReason $reason, ?Timer $timer): void
    {
        $appointment->fill(['state' => $state, 'end_reason' => $reason]);
        AppointmentRecords::schedule($appointment, $timer);
        AggregateVersion::advance($appointment, $appointment->version);
        AppointmentRecords::guarded(fn () => $appointment->save());
    }
}
