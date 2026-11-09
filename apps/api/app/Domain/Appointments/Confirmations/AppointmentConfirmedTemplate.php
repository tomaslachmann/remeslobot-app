<?php

namespace App\Domain\Appointments\Confirmations;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\Outbound\MessageTemplate;
use App\Domain\Rooms\Outbound\Windows\Weekends\WeekendWindow;
use App\Support\Time\SpokenTime;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Bára slíbila, že termín ověří, a ozývá se s výsledkem (#673, zakladatel 5. 11. 2026: „Karta, až
 * pak potvrdí (Recommended)“). Pevný text z kódu, čas je začátek termínu z databáze v pásmu firmy,
 * model se ho nedotkne (invariant odchozí zprávy, #216). Zákazník se dozví jen začátek: délku práce
 * často neřekl (`minutes: null`) a konec v podržení je jen odhad, který nikdo nepotvrdil.
 *
 * Smí odejít stejně jako připomínka, v běžných hodinách i o víkendu (zakladatel 9. 11. 2026: „Jako
 * připomínka (Recommended)“). Platí do začátku termínu: potvrzení, které do té doby neodešlo, už
 * nedává smysl a řemeslník se to dozví ({@see UndeliveredConfirmation}).
 */
final readonly class AppointmentConfirmedTemplate extends MessageTemplate
{
    public const string NAME = 'appointment_confirmed';

    public function __construct(
        private CarbonImmutable $start,
        private Timezone $timezone,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function sendWindow(): string
    {
        return WeekendWindow::NAME;
    }

    public function validUntil(): CarbonImmutable
    {
        return $this->start;
    }

    public function render(AssistantPersona $persona): string
    {
        $at = SpokenTime::on($this->start, $this->timezone);

        // Pozdrav přidá až převzetí (#720): text nevzniká s vědomím, jestli zprávu začne představení.
        return $persona->gender->pick('Tak jsem to ověřila', 'Tak jsem to ověřil')." a platí to: {$at} s vámi počítáme. Kdyby se vám to přestalo hodit, stačí mi napsat.";
    }
}
