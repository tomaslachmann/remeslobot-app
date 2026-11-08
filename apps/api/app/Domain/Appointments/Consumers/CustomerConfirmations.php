<?php

namespace App\Domain\Appointments\Consumers;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Confirmations\AppointmentConfirmedTemplate;
use App\Domain\Appointments\Confirmations\ConfirmationKey;
use App\Domain\Appointments\Events\AppointmentAgreed;
use App\Domain\Appointments\Proposer;
use App\Domain\Appointments\Rechecks\StillAgreed\StillAgreedRecheck;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Jobs\JobCustomerRoom;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;

/**
 * Řemeslník potvrdil termín, který Bára zákazníkovi podržela a slíbila, že ho ověří: zákazník se to
 * dozví (#673, zakladatel 5. 11. 2026: „Karta, až pak potvrdí (Recommended)“). Jde to šablonou
 * ({@see AppointmentConfirmedTemplate}), ne tahem: čas je z termínu a zpráva nezávisí na modelu.
 *
 * Nic se nepošle, když termín podržel někdo jiný než Bára, když ho nepotvrdil řemeslník (s povolením
 * oblasti ho Bára domluví sama a řekne to v tahu tvrzením `appointment`, zákazník přes odkaz to ví
 * sám), nebo když už mezitím skončil. Zahajuje ji parťák (`initiated_by = assistant`): zákazník teď
 * nepsal, takže platí tiché hodiny, strop i přeověření před odesláním (termín zrušený dřív, než
 * zpráva odejde, {@see StillAgreedRecheck}). Režim „mluvím jen já“ odmítne hranice, odmítnutí je
 * výsledek a konzument ho nechá být (ADR 0038).
 *
 * Začíná od nasazení: starším domluveným termínům potvrzení nepatří.
 */
final readonly class CustomerConfirmations implements Consumer
{
    public function __construct(private CustomerOutbox $outbox) {}

    public function name(): string
    {
        return 'appointments.customer_confirmations';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->is(AppointmentAgreed::class) || $event->actorKind !== ActorKind::Tradesman->value) {
            return;
        }
        $appointment = Appointment::query()->find($event->aggregateId);
        $roomId = $appointment === null ? null : JobCustomerRoom::of($appointment->job_id);
        if ($appointment?->state !== AppointmentState::Agreed || $appointment->proposed_by !== Proposer::Assistant || $roomId === null) {
            return;
        }

        $this->outbox->send(
            Actor::assistant($event->companyId),
            $roomId,
            new AppointmentConfirmedTemplate($appointment->startsAt(), Company::current()->timezone),
            InitiatedBy::Assistant,
            ConfirmationKey::of($appointment->id),
        );
    }
}
