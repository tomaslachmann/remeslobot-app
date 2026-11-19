<?php

namespace App\Domain\Appointments\Consumers;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Result;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Confirmations\AppointmentConfirmedTemplate;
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
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\QuietHours;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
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
 * ne výjimka (ADR 0038). Když je hned jasné, že do začátku termínu neodejde (i kvůli oknu, které se
 * zavře během okna na vrácení), řekne to Bára řemeslníkovi
 * rovnou, ne až se zpráva stáhne ({@see UndeliveredConfirmation}): zakladatel 9. 11. 2026, „Jako
 * připomínka (Recommended)“. Závisí-li to na jeho odpovědi o víkendu, napevno nic neslíbí.
 *
 * Když zákazník mezitím napíše, přeověření `customer_wrote` potvrzení stáhne; tah, který na jeho zprávu
 * odpovídá, dostane termín v `unheard_confirmations` a Bára mu to řekne sama ({@see UnheardConfirmations}, #793).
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
        $template = $this->templates->render(AppointmentConfirmedTemplate::NAME, AppointmentTime::in(Company::current()->timezone, $start));
        $sent = $this->outbox->send(Actor::assistant($event->companyId), $roomId, $template, InitiatedBy::Assistant, ConfirmationKey::of($appointment->id));

        if (! $sent->ok() || $this->tooLate($template->sendWindow(), $sent, $start)) {
            $this->undelivered->tell($event->companyId, $appointment->id, $sent->ok() && $this->dependsOnWeekend($template->sendWindow(), $sent, $start));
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
