<?php

namespace App\Domain\Appointments\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Ceiling\ConcernsJob;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Appointments\AppointmentCustomer;
use App\Domain\Appointments\AppointmentJob;
use App\Domain\Appointments\Confirmations\AgreedOutsideApp;
use App\Domain\Appointments\Internal\AppointmentAccess;
use App\Domain\Appointments\Internal\AppointmentSpan;
use App\Domain\Appointments\Internal\AppointmentStates;
use App\Domain\Appointments\Lifecycle\Command;
use App\Domain\Appointments\Lifecycle\Lifecycle;
use App\Support\Time\TimeRange;
use LogicException;

/**
 * Přesun termínu, který řemeslník domluvil se zákazníkem mimo aplikaci (po telefonu, osobně), zapsaný rovnou jako
 * domluvený (#1601, cesta #1598; zakladatel 25. 11. 2026: „Sama na výslovný pokyn (Doporučeno)“). Je to týž přesun jako
 * z karty (`propose` za stranu řemeslníka, {@see ProposeAppointmentTime::proposeAs()}) a hned po něm týž zápis domluveného
 * jako u {@see RecordAgreedAppointment} (`record_agreed`), v jedné transakci: domluvený termín nahradí nový termín
 * (automat náhrady beze změny), nabídka čekající na zákazníka dostane nový čas a je domluvená. Zákazník nic nedostane:
 * událost nese `agreed_outside_app` ({@see AgreedOutsideApp}).
 *
 * Jen strana řemeslníka, třída rizika a hranice aktéra jako u {@see RecordAgreedAppointment}. Termín, který už začal,
 * přesunout nejde (jedna definice „začal“, {@see CancelForTradesman::started()}). Čas domluveného termínu odmítne
 * databáze (`time_taken`), čas jiného čekajícího termínu `collides_with_pending`; druhý přesun téhož termínu je
 * `reschedule_pending`. Verze je ta, kterou Bára četla.
 */
final readonly class RecordAgreedReschedule implements Action, ConcernsCustomer, ConcernsJob, CustomerNever, FreeForUser
{
    /**
     * @param  list<TimeRange>  $during  části nového času
     */
    public function __construct(
        public string $appointmentId,
        public array $during,
        public int $expectedVersion,
    ) {}

    public function customerId(): string
    {
        return AppointmentCustomer::ofAppointment($this->appointmentId);
    }

    public function jobId(): string
    {
        return AppointmentJob::ofAppointment($this->appointmentId);
    }

    /**
     * @return array{appointment_id: string, state: string, version: int, starts_unix: int, ends_unix: int, replaces_appointment_id: string|null}
     *
     * @throws Rejection `tradesman_side_only`, `appointment_started`, `transition_not_allowed`, `reschedule_pending`,
     *                   `time_taken`, `collides_with_pending`, konflikt verze
     */
    public function handle(ActionContext $context): array
    {
        if (! $context->actor->actsForUser()) {
            throw new Rejection(RecordAgreedAppointment::TRADESMAN_ONLY, 'Přesun domluvený mimo aplikaci zapisuje jen řemeslník, nebo Bára na jeho pokyn.');
        }
        [$appointment, $party] = AppointmentAccess::locked($context, $this->appointmentId, $this->expectedVersion);
        if (CancelForTradesman::started($appointment)) {
            throw new Rejection(CancelForTradesman::STARTED, 'Termín už začal nebo proběhl, přesunout ho nejde.');
        }
        $side = $party->side($context->actor);
        $moved = ProposeAppointmentTime::proposeAs($context, $appointment, $party, Lifecycle::transition(Command::Propose, $appointment->state, $side), $this->during, clearOfPending: true);
        [$new] = AppointmentAccess::locked($context, $moved['appointment_id'], null);
        $result = AppointmentStates::apply($context, $new, Lifecycle::transition(Command::RecordAgreed, $new->state, $side));
        $parts = $new->parts();

        return [
            ...$result,
            ...AppointmentSpan::unix($parts !== [] ? $parts : throw new LogicException("Termín {$new->id} nemá části.")),
            'replaces_appointment_id' => $new->replaces_appointment_id,
        ];
    }
}
