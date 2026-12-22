<?php

namespace App\Domain\Appointments\Consumers;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Result;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Confirmations\AgreedOutsideApp;
use App\Domain\Appointments\Confirmations\AppointmentConfirmedTemplate;
use App\Domain\Appointments\Confirmations\ConfirmationInRoom;
use App\Domain\Appointments\Confirmations\ConfirmationKey;
use App\Domain\Appointments\Confirmations\UndeliveredConfirmation;
use App\Domain\Appointments\Confirmations\UnheardConfirmations;
use App\Domain\Appointments\Events\AppointmentAgreed;
use App\Domain\Appointments\Proposer;
use App\Domain\Appointments\Rechecks\StillAgreed\StillAgreedRecheck;
use App\Domain\Appointments\Templates\AppointmentTime;
use App\Domain\Company\Company;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Jobs\JobCustomerRoom;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Events\MessageQueued;
use App\Domain\Rooms\Outbound\PersonContact;
use App\Domain\Rooms\Outbound\QuietHours;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\Outbound\Windows\MessageWindows;
use App\Domain\Rooms\Outbound\Windows\WindowQuestion;
use App\Domain\Rooms\RoomMessage;
use Carbon\CarbonImmutable;

/**
 * Řemeslník potvrdil termín, který Bára zákazníkovi podržela a slíbila, že ho ověří: zákazník se to
 * dozví (#673, zakladatel 5. 11. 2026: „Karta, až pak potvrdí (Recommended)“). Jde to šablonou
 * ({@see AppointmentConfirmedTemplate}), ne tahem: čas je z termínu a zpráva nezávisí na modelu.
 *
 * Nic se nepošle, když termín podržel někdo jiný než Bára, když je domluvený mimo aplikaci ({@see AgreedOutsideApp},
 * #1598), když potvrzení k němu už v místnosti je, třeba ho mezitím poslalo myšlení v povolené oblasti
 * ({@see ConfirmationInRoom}, totéž čte nabídka `appointment_confirmed`, #1615), když ho nepotvrdil řemeslník (s povolením
 * oblasti ho Bára domluví sama a řekne to v tahu tvrzením `appointment`, zákazník přes odkaz to ví
 * sám), nebo když už mezitím skončil. Zahajuje ji parťák (`initiated_by = assistant`): zákazník teď
 * nepsal, takže platí tiché hodiny, strop i přeověření před odesláním (termín zrušený dřív, než
 * zpráva odejde, {@see StillAgreedRecheck}). Odmítnutí hranicí (třeba „mluvím jen já“) je výsledek,
 * ne výjimka (ADR 0038). Když je hned jasné, že do začátku termínu neodejde (i kvůli oknu, které se
 * zavře během okna na vrácení), řekne to Bára řemeslníkovi
 * rovnou, ne až se zpráva stáhne ({@see UndeliveredConfirmation}): zakladatel 9. 11. 2026, „Jako
 * připomínka (Recommended)“. Závisí-li to na jeho odpovědi o víkendu, napevno nic neslíbí.
 *
 * Když zákazník mezitím napíše, přeověření `customer_wrote` potvrzení stáhne; tahy na jeho zprávy dostávají
 * termín v `unheard_confirmations`, dokud mu ho Bára sama neřekne ({@see UnheardConfirmations}, #793). Když ho
 * v odpovědi neřekne, odejde potvrzení znovu hned po ní (pojistka, {@see self::afterUnheard()}).
 *
 * Začíná od nasazení: starším domluveným termínům potvrzení nepatří.
 */
final readonly class CustomerConfirmations implements Consumer
{
    public function __construct(
        private CustomerOutbox $outbox,
        private MessageTemplates $templates,
        private UndeliveredConfirmation $undelivered,
        private MessageWindows $windows,
        private WindowQuestion $question,
        private QuietHours $quietHours,
        private UnheardConfirmations $unheard,
        private AgreedOutsideApp $outsideApp,
        private PersonContact $contact,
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
        if ($event->is(MessageQueued::class)) {
            $this->afterUnheard($event);

            return;
        }
        if (! $event->is(AppointmentAgreed::class) || $event->actorKind !== ActorKind::Tradesman->value) {
            return;
        }
        $appointment = Appointment::query()->find($event->aggregateId);
        // Čas, který Bára zákazníkovi navrhla a řemeslník ho sám zapsal jako domluvený mimo aplikaci (#1598), zákazník zná:
        // zastaví ho jen příznak domluvy. Nový zápis mimo aplikaci zastaví už `proposed_by` (navrhl ho řemeslník) a zápis
        // Bárou za řemeslníka už aktér události (`assistant`).
        if ($appointment?->standsAgreed() !== true || $appointment->proposed_by !== Proposer::Assistant || $this->outsideApp->of($appointment->id)) {
            return;
        }
        $roomId = JobCustomerRoom::of($appointment->job_id);
        if ($roomId === null) {
            $this->undelivered->tell($event->companyId, $appointment->id);

            return;
        }

        if (ConfirmationInRoom::exists($roomId, $appointment->id)) {
            return;
        }

        $this->confirm($event->companyId, $appointment, $roomId, ConfirmationKey::of($appointment->id));
    }

    /**
     * Pojistka (#793, zakladatel 19. 11. 2026: „Pojistka šablonou“): Bára zákazníkovi napsala a termín, který neslyšel
     * ({@see UnheardConfirmations}), mu neřekla tvrzením `appointment`. Potvrzení pak odejde znovu hned po její zprávě,
     * s klíčem z její zprávy. Zprávu řemeslníka ani potvrzení samo pojistka nespouští; čekající karta s tvrzením
     * k termínu ji nespustí, zamítnutá už ano.
     */
    private function afterUnheard(StoredEvent $event): void
    {
        $message = RoomMessage::query()->find($event->aggregateId);
        if ($message === null || $message->author_kind !== AuthorKind::Assistant || $message->template === AppointmentConfirmedTemplate::NAME) {
            return;
        }
        foreach ($this->unheard->appointments($message->room_id) as $appointment) {
            $this->confirm($event->companyId, $appointment, $message->room_id, ConfirmationKey::after($appointment->id, $message->id));
        }
    }

    /** Potvrzení termínu `$appointment` šablonou do místnosti `$roomId` pod klíčem `$key`; řemeslníkovi řekne, když do začátku neodejde. */
    private function confirm(string $companyId, Appointment $appointment, string $roomId, string $key): void
    {
        $start = $appointment->startsAt();
        $template = $this->templates->render(AppointmentConfirmedTemplate::NAME, AppointmentTime::in(Company::current()->timezone, $start));
        // Zákazníkovi, který sám ještě nenapsal (psala jen kontaktní osoba), jde na zapsaný kontakt (#1921, #137).
        $via = $this->contact->firstChannel($roomId);
        $sent = $this->outbox->send(Actor::assistant($companyId), $roomId, $template, InitiatedBy::Assistant, $key, via: $via, reachableOnly: $via !== null);

        if (! $sent->ok() || $this->tooLate($template->sendWindow(), $sent, $start)) {
            $this->undelivered->tell($companyId, $appointment->id, $sent->ok() && $this->dependsOnWeekend($template->sendWindow(), $sent, $start));
        }
    }

    /** Otevře se okno zpráv `$window` (okno šablony) až po začátku termínu, když zpráva nejdřív vyjde po okně na vrácení? */
    private function tooLate(string $window, Result $sent, CarbonImmutable $start): bool
    {
        $company = Company::current();
        $opensAt = $this->quietHours->opensAt($company, self::earliest($sent), $this->windows->get($window)->of($company));

        return $opensAt === null || $opensAt >= $start;
    }

    /** Zadržel zprávu jen výslovně zakázaný víkend, na který se Bára řemeslníka ptá? */
    private function dependsOnWeekend(string $window, Result $sent, CarbonImmutable $start): bool
    {
        return $this->question->asks(Company::current(), $this->windows->get($window), self::earliest($sent), $start);
    }

    /** Konec okna na vrácení: dřív zpráva nevyjde, ani když je teď okno zpráv otevřené. */
    private static function earliest(Result $sent): CarbonImmutable
    {
        $dispatchAfter = $sent->data['dispatch_after'] ?? null;

        return is_string($dispatchAfter) ? CarbonImmutable::parse($dispatchAfter) : CarbonImmutable::now();
    }
}
