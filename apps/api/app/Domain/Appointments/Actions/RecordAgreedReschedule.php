<?php

namespace App\Domain\Appointments\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Ceiling\ConcernsJob;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Appointments\AppointmentCustomer;
use App\Domain\Appointments\AppointmentJob;
use App\Domain\Appointments\Booking\CollisionGuard;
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
 * domluvený (#1913, díl B z #1601; cesta zápisu domluveného #1598, zakladatel 25. 11. 2026: „Sama na výslovný pokyn
 * (Doporučeno)“). Je to týž přesun jako z karty (`propose` za stranu řemeslníka, {@see ProposeAppointmentTime::proposeAs()})
 * a v téže transakci týž zápis domluveného jako u {@see RecordAgreedAppointment} (`record_agreed`): domluvený termín
 * nahradí nový termín (automat náhrady beze změny), nabídka čekající na zákazníka dostane nový čas a je domluvená.
 * Zákazník nic nedostane: událost nese `agreed_outside_app` ({@see AgreedOutsideApp}).
 *
 * Jen strana řemeslníka: řemeslník sám, nebo Bára na jeho výslovný pokyn ({@see Actor::assistantFor()}), třída rizika
 * a hranice aktéra jako u {@see RecordAgreedAppointment}. Nový čas smí být i minulý (zpětný zápis domluveného, zakladatel
 * 11. 12. 2026: „Ano, zpětný zápis má jít (Doporučeno)“); termín, který už začal, se nepřesouvá (jedna definice „začal“,
 * {@see CancelForTradesman::started()}). Čas domluveného termínu odmítne databáze (`time_taken`), čas jiného čekajícího
 * termínu {@see CollisionGuard::refuse()} (`collides_with_hold`) jako u zápisu domluveného; druhý přesun téhož
 * domluveného termínu, dokud první čeká, je `reschedule_pending`.
 */
final readonly class RecordAgreedReschedule implements ConcernsCustomer, ConcernsJob, CustomerNever, ExpectsVersion, FreeForUser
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
     * @return array{appointment_id: string, state: string, version: int, starts_unix: int, ends_unix: int, previous_starts_unix: int, previous_ends_unix: int}
     *
     * @throws Rejection `tradesman_side_only`, `appointment_started`, `transition_not_allowed`, `reschedule_pending`,
     *                   `time_taken`, `collides_with_hold` a odmítnutí {@see ProposeAppointmentTime::proposeAs()}
     */
    public function handle(ActionContext $context): array
    {
        if (! $context->actor->actsForUser()) {
            throw new Rejection(RecordAgreedAppointment::TRADESMAN_ONLY, 'Přesun domluvený mimo aplikaci zapisuje řemeslník. Můžu ho zapsat i já, když mi to řekne.');
        }
        [$appointment, $party] = AppointmentAccess::locked($context, $this->appointmentId, $this->expectedVersion);
        if (CancelForTradesman::started($appointment)) {
            throw new Rejection(CancelForTradesman::STARTED, 'Termín už začal nebo proběhl, přesunout ho nejde.');
        }
        $before = $appointment->parts();
        $previous = AppointmentSpan::unix($before !== [] ? $before : throw new LogicException("Termín {$appointment->id} nemá části."));
        $side = $party->side($context->actor);
        $moved = ProposeAppointmentTime::proposeAs($context, $appointment, $party, Lifecycle::transition(Command::Propose, $appointment->state, $side), $this->during, alreadyAgreed: true);
        // Přesun domluveného je nový termín, nabídka zůstává týmž řádkem; obojí teď čeká na zákazníka a zapíše se jako domluvené.
        $newId = $moved['appointment_id'] ?? null;
        [$new] = AppointmentAccess::locked($context, is_string($newId) ? $newId : throw new LogicException('Přesun nevrátil termín.'), null);
        $result = AppointmentStates::apply($context, $new, Lifecycle::transition(Command::RecordAgreed, $new->state, $side));
        // Srážku s čekajícím termínem jiného zákazníka zápis nerozhoduje, stejně jako zápis domluveného termínu.
        app(CollisionGuard::class)->refuse($new);
        $parts = $new->parts();

        // Nový i původní čas pro krok v deníku (`AgreedRescheduleStep`), který vidí jen výsledek příkazu (review #1929 L1).
        return [
            ...$result,
            ...AppointmentSpan::unix($parts !== [] ? $parts : throw new LogicException("Termín {$new->id} nemá části.")),
            'previous_starts_unix' => $previous['starts_unix'],
            'previous_ends_unix' => $previous['ends_unix'],
        ];
    }
}
