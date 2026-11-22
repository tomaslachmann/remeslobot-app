<?php

namespace App\Domain\Appointments\Confirmations;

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
 * Bára slíbila, že termín ověří, a ozývá se s výsledkem (#673, zakladatel 5. 11. 2026: „Karta, až
 * pak potvrdí (Recommended)“). Pevný text z kódu, čas je začátek termínu z tvrzení {@see AppointmentTime}
 * (z databáze, v pásmu firmy), model se ho nedotkne (invariant odchozí zprávy, #216). Zákazník se dozví jen začátek: délku práce
 * často neřekl (`minutes: null`) a konec v podržení je jen odhad, který nikdo nepotvrdil.
 *
 * Smí odejít stejně jako připomínka, v běžných hodinách i o víkendu (zakladatel 9. 11. 2026: „Jako
 * připomínka (Recommended)“). Platí do začátku termínu: potvrzení, které do té doby neodešlo, už
 * nedává smysl a řemeslník se to dozví ({@see UndeliveredConfirmation}).
 */
final readonly class AppointmentConfirmedTemplate extends MessageTemplate
{
    public const string NAME = 'appointment_confirmed';

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Potvrzuje zákazníkovi termín, tedy závazek: oblast termínů (#227, ticket řádky 4 a 9).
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

    public function sendWindow(): string
    {
        return WeekendWindow::NAME;
    }

    public function validUntil(TemplateClaims $claims): CarbonImmutable
    {
        return $claims->get(AppointmentTime::class)->startsAt;
    }

    public function text(TemplateClaims $claims, AssistantPersona $persona): string
    {
        $time = $claims->get(AppointmentTime::class);
        $at = SpokenTime::on($time->startsAt, $time->timezone());

        // Pozdrav přidá až převzetí (#720): text nevzniká s vědomím, jestli zprávu začne představení.
        return $persona->gender->pick('Tak jsem to ověřila', 'Tak jsem to ověřil')." a platí to: {$at} s vámi počítáme. Kdyby se vám to přestalo hodit, stačí mi napsat.";
    }
}
