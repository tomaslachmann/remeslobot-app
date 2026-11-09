<?php

namespace App\Domain\Appointments\Consumers;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Result;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Confirmations\AppointmentConfirmedTemplate;
use App\Domain\Appointments\Confirmations\ConfirmationKey;
use App\Domain\Appointments\Confirmations\UndeliveredConfirmation;
use App\Domain\Appointments\Events\AppointmentAgreed;
use App\Domain\Appointments\Proposer;
use App\Domain\Appointments\Rechecks\StillAgreed\StillAgreedRecheck;
use App\Domain\Company\Company;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Jobs\JobCustomerRoom;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Windows\MessageWindows;
use App\Domain\Rooms\Outbound\Windows\WindowQuestion;
use Carbon\CarbonImmutable;

/**
 * Řemeslník potvrdil termín, který Bára zákazníkovi podržela a slíbila, že ho ověří: zákazník se to
 * dozví (#673, zakladatel 5. 11. 2026: „Karta, až pak potvrdí (Recommended)“). Jde to šablonou
 * ({@see AppointmentConfirmedTemplate}), ne tahem: čas je z termínu a zpráva nezávisí na modelu.
 *
 * Nic se nepošle, když termín podržel někdo jiný než Bára, když ho nepotvrdil řemeslník (s povolením
 * oblasti ho Bára domluví sama a řekne to v tahu tvrzením `appointment`, zákazník přes odkaz to ví
 * sám), nebo když už mezitím skončil. Zahajuje ji parťák (`initiated_by = assistant`): zákazník teď
 * nepsal, takže platí tiché hodiny, strop i přeověření před odesláním (termín zrušený dřív, než
 * zpráva odejde, {@see StillAgreedRecheck}). Odmítnutí hranicí (třeba „mluvím jen já“) je výsledek,
 * ne výjimka (ADR 0038). Když je hned jasné, že do začátku termínu neodejde, řekne to Bára řemeslníkovi
 * rovnou, ne až se zpráva stáhne ({@see UndeliveredConfirmation}): zakladatel 9. 11. 2026, „Jako
 * připomínka (Recommended)“. Závisí-li to na jeho odpovědi o víkendu, napevno nic neslíbí.
 *
 * TODO(#793): když zákazník mezitím napíše, přeověření `customer_wrote` potvrzení stáhne a výsledek
 * slíbeného ověření se nedozví; Bára dostane fakt, že termín je potvrzený, a řekne to sama.
 *
 * Začíná od nasazení: starším domluveným termínům potvrzení nepatří.
 */
final readonly class CustomerConfirmations implements Consumer
{
    public function __construct(
        private CustomerOutbox $outbox,
        private UndeliveredConfirmation $undelivered,
        private MessageWindows $windows,
        private WindowQuestion $question,
    ) {}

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
        if ($appointment?->standsAgreed() !== true || $appointment->proposed_by !== Proposer::Assistant) {
            return;
        }
        $roomId = JobCustomerRoom::of($appointment->job_id);
        if ($roomId === null) {
            $this->undelivered->tell($event->companyId, $appointment->id);

            return;
        }

        $start = $appointment->startsAt();
        $template = new AppointmentConfirmedTemplate($start, Company::current()->timezone);
        $sent = $this->outbox->send(Actor::assistant($event->companyId), $roomId, $template, InitiatedBy::Assistant, ConfirmationKey::of($appointment->id));

        if (! $sent->ok()) {
            $this->undelivered->tell($event->companyId, $appointment->id);
        } elseif (self::heldToStart($sent, $start)) {
            $this->undelivered->tell($event->companyId, $appointment->id, $this->dependsOnWeekend($template, $start));
        }
    }

    /** Čeká zpráva až do začátku termínu, takže včas neodejde? */
    private static function heldToStart(Result $sent, CarbonImmutable $start): bool
    {
        $heldUntil = $sent->data['held_until'] ?? null;

        return is_string($heldUntil) && CarbonImmutable::parse($heldUntil) >= $start;
    }

    /** Zadržela zprávu jen výslovně zakázaný víkend, na který se Bára řemeslníka zeptala? */
    private function dependsOnWeekend(AppointmentConfirmedTemplate $template, CarbonImmutable $start): bool
    {
        return $this->question->asks(Company::current(), $this->windows->get($template->sendWindow()), CarbonImmutable::now(), $start);
    }
}
