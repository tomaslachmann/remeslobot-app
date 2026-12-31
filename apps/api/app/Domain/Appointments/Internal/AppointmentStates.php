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
use App\Domain\Appointments\Actions\CancelForCustomer;
use App\Domain\Appointments\Actions\ProposeAppointmentTime;
use App\Domain\Appointments\Actions\RescheduleForCustomer;
use App\Domain\Appointments\Actions\WithdrawHeldTime;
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
     * jehož původ to dovolí ({@see Proposer::confirmableForCustomerBy()}): čas, který navrhl řemeslník, a čas, který
     * vybral parťák, jen s povolením oblasti (#1615, samostatnost jako dohoda, zakladatel 5. 12. 2026). Podržení čekající
     * na řemeslníka takhle domluvit nejde. Jediná cesta do domluveného, kde stranu neurčuje modul aktéra; volá ji jen
     * {@see AcceptOfferedTime}.
     *
     * Parťák jedná jen pod stropem brány s rozsahem zákazníka ({@see self::boundToCustomer()}).
     *
     * @return array{appointment_id: string, state: string, version: int}
     *
     * @throws Rejection
     */
    public static function acceptOffer(ActionContext $context, Appointment $appointment): array
    {
        $transition = Lifecycle::transition(Command::Confirm, $appointment->state, Side::Customer);
        if (! self::boundToCustomer($context->actor) || ! $appointment->proposed_by->confirmableForCustomerBy($context->actor)) {
            throw new Rejection(AcceptOfferedTime::NOT_OFFERED, 'Za zákazníka můžu potvrdit jen čas schválený řemeslníkem nebo čas vybraný s povolením pro danou oblast.');
        }

        return self::enter($context, $appointment, $transition);
    }

    /**
     * Zákazník v rozhovoru odvolal vlastní čekající žádost (#1210, zakladatel 18. 11. 2026: „Bára uvolní a řekne to
     * (Recommended)“) a parťák ji stáhne za stranu zákazníka: stejný řádek automatu jako stažení přes odkaz
     * (`cancel` termínu čekajícího na řemeslníka, {@see EndReason::Withdrawn}). Jestli zákazník odvolal, posoudil model
     * (ADR 0041); kód hlídá hranici jako u {@see self::acceptOffer()}: jen aktér na straně zákazníka pod stropem s rozsahem
     * zákazníka (nebo zákazník přes odkaz) a jen termín čekající na řemeslníka. Domluvený termín tudy nezruší: ruší se
     * podle dosavadních pravidel. Volá ji jen {@see WithdrawHeldTime}.
     *
     * @return array{appointment_id: string, state: string, version: int}
     *
     * @throws Rejection
     */
    public static function withdrawForCustomer(ActionContext $context, Appointment $appointment): array
    {
        self::requireForCustomer($context, $appointment, AppointmentState::AwaitingTradesman, new Rejection(WithdrawHeldTime::NOT_PENDING, 'Za zákazníka jde stáhnout jen jeho žádost, která čeká na řemeslníka.'));

        return self::enter($context, $appointment, Lifecycle::transition(Command::Cancel, $appointment->state, Side::Customer));
    }

    /**
     * Zákazník v rozhovoru ruší domluvený termín (#1605, zakladatel 25. 11. 2026: „Vyřídí sama (Doporučeno)“, zrušení
     * provede) a parťák ho zruší za stranu zákazníka: stejný řádek automatu jako zrušení přes odkaz (`cancel` domluveného
     * termínu, {@see EndReason::Cancelled}), takže jeho čekající přesun uvolní systém. Hranice jako u
     * {@see self::withdrawForCustomer()}, jen pro domluvený termín. Volá ji jen {@see CancelForCustomer}.
     *
     * @return array{appointment_id: string, state: string, version: int}
     *
     * @throws Rejection
     */
    public static function cancelForCustomer(ActionContext $context, Appointment $appointment): array
    {
        self::requireForCustomer($context, $appointment, AppointmentState::Agreed, new Rejection(CancelForCustomer::NOT_AGREED, 'Za zákazníka jde zrušit jen jeho domluvený termín.'));

        return self::enter($context, $appointment, Lifecycle::transition(Command::Cancel, $appointment->state, Side::Customer));
    }

    /**
     * Přechod změny času za stranu zákazníka: stejné řádky automatu jako přes odkaz (`propose`). U domluveného termínu nový
     * čas potvrdí řemeslník a původní platí do potvrzení (#1605), termín čekající na řemeslníka dostane nový čas a čeká na
     * něj dál (#137). Čas, který čeká na zákazníka, sem nepatří. Hranice jako u {@see self::cancelForCustomer()}; nový čas zapíše volající
     * ({@see ProposeAppointmentTime::proposeAs()}). Volá ji jen {@see RescheduleForCustomer}.
     *
     * @throws Rejection
     */
    public static function rescheduleForCustomer(ActionContext $context, Appointment $appointment): Transition
    {
        $state = $appointment->state === AppointmentState::AwaitingTradesman ? AppointmentState::AwaitingTradesman : AppointmentState::Agreed;
        self::requireForCustomer($context, $appointment, $state, new Rejection(CancelForCustomer::NOT_AGREED, 'Za zákazníka jde změnit jen čas termínu, který je domluvený nebo čeká na řemeslníka.'));

        return Lifecycle::transition(Command::Propose, $appointment->state, Side::Customer);
    }

    /**
     * Jediná hranice kroků parťáka za stranu zákazníka mimo modul aktéra: aktér vázaný na zákazníka ({@see self::boundToCustomer()})
     * a termín ve stavu `$state`; jinak `$refusal`.
     *
     * @throws Rejection
     */
    private static function requireForCustomer(ActionContext $context, Appointment $appointment, AppointmentState $state, Rejection $refusal): void
    {
        if (! self::boundToCustomer($context->actor) || $appointment->state !== $state) {
            throw $refusal;
        }
    }

    /**
     * Jedná aktér za stranu zákazníka v rozsahu jednoho zákazníka? Parťák jen pod stropem brány s rozsahem zákazníka
     * (`scoped`): rozsah zákazníka rozhovoru hlídá strop, akce sama zákazníka nezná, takže parťák bez stropu (konzument)
     * nebo pod stropem bez rozsahu (schválený odložený příkaz, {@see VerdictCeiling::explicit()}) by jednal za kteréhokoli
     * zákazníka firmy (review #1089 L2, kolo 2 L1). Zákazník přes odkaz jedná sám za sebe.
     */
    private static function boundToCustomer(Actor $actor): bool
    {
        return $actor->actsForCustomer() && ($actor->ceiling?->scoped === true || $actor->kind === ActorKind::CustomerLink);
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
            $context->record($transition->event, $appointment->id, [...$event->payloadOf($appointment, $superseded), ...$transition->eventPayload]);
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
