<?php

namespace App\Domain\Appointments\Reminders;

use App\Domain\Appointments\Templates\AppointmentTime;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\AppointmentsArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;
use App\Domain\Rooms\Outbound\Windows\Weekends\WeekendWindow;
use App\Support\Time\SpokenTime;
use Carbon\CarbonImmutable;

/**
 * Šablona připomínky termínu, který čeká na zákazníka (CONTEXT: Šablona zprávy): pevný text
 * z kódu, čas termínu z tvrzení {@see AppointmentTime} česky v pásmu firmy ({@see SpokenTime},
 * „úterý 10. 11. v 10:00“). Je to `confirm_reminder` z #230 a #231 (dřív `appointment_reminder`):
 * kdy ji poslat, rozhoduje myšlení (#231), dřív ji posílal dočasný konzument na `appointment.hold_expiring`.
 *
 * Smí odejít i o víkendu v běžných denních hodinách (rozhodnutí zakladatele 3. 11. 2026: „podle
 * mě v normalnich hodinach o vikendu poslat pripominku je ok“) a platí do lhůty na potvrzení:
 * když do ní odejít nemůže (pevná zeď 22–06), stáhne se bez otázky (rozhodnutí manažera k review
 * #186, kolo 3).
 */
final readonly class ReminderTemplate extends MessageTemplate
{
    public const string NAME = 'confirm_reminder';

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Žádá zákazníka, ať termín potvrdí, aby ho šlo držet: z myšlení jde podle samostatnosti oblasti termínů (#231,
     * „podle samostatnosti oblasti `appointments`“).
     *
     * @return class-string<TemplateArea>
     */
    public function area(): string
    {
        return AppointmentsArea::class;
    }

    public function requires(): array
    {
        return [AppointmentTime::class];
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
     * Platnost se bere jen při zařazení a zprávě ve frontě se neposouvá. Když řemeslník zvolí „Ještě počkat“, lhůta
     * termínu se posune a myšlení smí poslat novou připomínku s novou lhůtou (#231, podnět `appointment.hold_extended`):
     * má nový klíč (verze termínu) a novou platnost. Starou, která do lhůty neodešla, fronta stáhla (`past_valid_until`)
     * a jako „dnes už dostal“ se nepočítá (`Rechecks::withoutStale()`); tu, která by ještě čekala, stáhne
     * `StillAwaitingRecheck` (jiná verze termínu).
     */
    public function validUntil(TemplateClaims $claims): ?CarbonImmutable
    {
        return $claims->get(AppointmentTime::class)->confirmBy;
    }

    public function text(TemplateClaims $claims, AssistantPersona $persona): string
    {
        $time = $claims->get(AppointmentTime::class);
        $at = SpokenTime::of($time->startsAt, $time->timezone());

        // Pozdrav přidá až převzetí (#720): text nevzniká s vědomím, jestli zprávu začne představení.
        return "Připomínám nabídnutý termín {$at}. Hodí se vám? Potvrďte ho prosím, ať ho můžu držet.";
    }
}
