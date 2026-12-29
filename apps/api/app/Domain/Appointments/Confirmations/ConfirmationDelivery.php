<?php

namespace App\Domain\Appointments\Confirmations;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Consumers\CustomerConfirmations;
use App\Domain\Appointments\Templates\AppointmentTime;
use App\Domain\Company\Company;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\PersonContact;
use App\Domain\Rooms\Outbound\QuietHours;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\Outbound\Windows\MessageWindows;
use App\Domain\Rooms\Outbound\Windows\WindowQuestion;
use App\Domain\Rules\Authorization\Consent;
use Carbon\CarbonImmutable;

/**
 * Potvrzení termínu zákazníkovi od kódu, jediná cesta odeslání: po souhlasu řemeslníka a jako pojistka po Bářině zprávě
 * ({@see CustomerConfirmations}) i po padlém přesunu (`ReturnedAppointment`, #2449). Jestli potvrzení odejít má, rozhoduje
 * volající.
 *
 * Když je hned jasné, že do začátku termínu neodejde (i kvůli oknu, které se zavře během okna na vrácení), řekne to Bára
 * řemeslníkovi rovnou, ne až se zpráva stáhne ({@see UndeliveredConfirmation}): zakladatel 9. 11. 2026, „Jako
 * připomínka (Recommended)“. Závisí-li to na jeho odpovědi o víkendu, napevno nic neslíbí. Čte ve firmě z kontextu
 * volajícího.
 */
final readonly class ConfirmationDelivery
{
    public function __construct(
        private CustomerOutbox $outbox,
        private MessageTemplates $templates,
        private UndeliveredConfirmation $undelivered,
        private MessageWindows $windows,
        private WindowQuestion $question,
        private QuietHours $quietHours,
        private PersonContact $contact,
    ) {}

    /**
     * Potvrzení termínu `$appointment` šablonou do místnosti `$roomId` pod klíčem `$key`; řemeslníkovi řekne, když do
     * začátku neodejde. Kdo potvrzení pustil, řekne volající v `$released`. Vrátí, jestli do začátku odejde.
     */
    public function send(string $companyId, Appointment $appointment, string $roomId, string $key, Consent $released): bool
    {
        $start = $appointment->startsAt();
        $template = $this->templates->render(AppointmentConfirmedTemplate::NAME, AppointmentTime::in(Company::current()->timezone, $start));
        // Zákazníkovi, který sám ještě nenapsal (psala jen kontaktní osoba), jde na zapsaný kontakt (#1921, #137).
        $via = $this->contact->firstChannel($roomId);
        $sent = $this->outbox->send(Actor::assistant($companyId), $roomId, $template, InitiatedBy::Assistant, $released, $key, via: $via, reachableOnly: $via !== null, jobId: $appointment->job_id);

        if ($sent->ok() && ! $this->tooLate($template->sendWindow(), $sent, $start)) {
            return true;
        }
        $this->undelivered->tell($companyId, $appointment->id, $sent->ok() && $this->dependsOnWeekend($template->sendWindow(), $sent, $start));

        return false;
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
