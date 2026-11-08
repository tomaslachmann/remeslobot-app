<?php

namespace App\Domain\Appointments\Reminders;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\Outbound\MessageTemplate;
use App\Domain\Rooms\Outbound\Windows\Weekends\WeekendWindow;
use App\Support\Time\SpokenTime;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Šablona připomínky termínu, který čeká na zákazníka (CONTEXT: Šablona zprávy): pevný text
 * z kódu, čas termínu česky v pásmu firmy ({@see SpokenTime}, „úterý 10. 11. v 10:00“).
 *
 * Smí odejít i o víkendu v běžných denních hodinách (rozhodnutí zakladatele 3. 11. 2026: „podle
 * mě v normalnich hodinach o vikendu poslat pripominku je ok“) a platí do lhůty na potvrzení:
 * když do ní odejít nemůže (pevná zeď 22–06), stáhne se bez otázky (rozhodnutí manažera k review
 * #186, kolo 3).
 */
final readonly class ReminderTemplate extends MessageTemplate
{
    public const string NAME = 'appointment_reminder';

    public function __construct(
        private TimeRange $during,
        private Timezone $timezone,
        private ?CarbonImmutable $validUntil = null,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Stejné okno, se kterým počítá časovač `hold_expiring`. Jádro domény na časovač odkazovat
     * nesmí (`NamedRegistryModulesTest`), shodu proto hlídá `AppointmentEventTimersTest`.
     */
    public function sendWindow(): string
    {
        return WeekendWindow::NAME;
    }

    /**
     * Lhůta na potvrzení: po ní nabídka neplatí a připomínka nedává smysl.
     *
     * TODO(#231): když řemeslník zvolí „ještě počkat“, lhůta se posune, ale připomínka už je
     * stažená (stahuje se ve lhůtě, před eskalací). Novou připomínku nebo posun platnosti
     * přinesou připomínky oběma stranám (#195, #231); tady se platnost bere jen při zařazení.
     */
    public function validUntil(): ?CarbonImmutable
    {
        return $this->validUntil;
    }

    public function render(AssistantPersona $persona): string
    {
        $at = SpokenTime::of($this->during->start, $this->timezone);

        // Pozdrav přidá až převzetí (#720): text nevzniká s vědomím, jestli zprávu začne představení.
        return "Připomínám nabídnutý termín {$at}. Hodí se vám? Potvrďte ho prosím, ať ho můžu držet.";
    }
}
