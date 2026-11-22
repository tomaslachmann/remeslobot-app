<?php

namespace App\Domain\Appointments\DayBefore;

use App\Domain\Appointments\Templates\AppointmentTime;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\AppointmentsArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;
use App\Domain\Rooms\Outbound\Windows\Weekends\WeekendWindow;
use App\Support\Time\SpokenTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Potvrzení termínu den předem zákazníkovi (#56 „Termín zítra“, přešlo do #195; #230): Bára se
 * ozve, že se s ním počítá, a zeptá se, jestli to platí. Pevný text z kódu, začátek termínu
 * z tvrzení {@see AppointmentTime}. Kdy ji poslat (a jestli vůbec, když zákazník potvrdil jinak),
 * rozhoduje myslící tah (#231).
 *
 * Text říká den a čas, ne „zítra“: zpráva může počkat na okno a odejít až v den termínu.
 * Je to připomínka termínu, smí proto odejít i o víkendu v běžných hodinách (zakladatel 3. 11. 2026:
 * „podle mě v normalnich hodinach o vikendu poslat pripominku je ok“); termín v pondělí by se jinak
 * den předem nepřipomněl. Platí do začátku termínu.
 */
final readonly class TomorrowConfirmTemplate extends MessageTemplate
{
    public const string NAME = 'tomorrow_confirm';

    public function name(): string
    {
        return self::NAME;
    }

    /** Připomenutí domluveného termínu: nic nového neslibuje, je neutrální (#227). Tvrzení musí být domluvený termín, hlídá to ten, kdo šablonu posílá. */
    public function area(): ?string
    {
        return null;
    }

    /** Je o termínu: drží ho zákaz zahajovat zprávy o termínech (#260). */
    public function topic(): string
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
        $at = Str::ucfirst(SpokenTime::on($time->startsAt, $time->timezone()));

        // Pozdrav přidá až převzetí (#720).
        return "{$at} s vámi počítáme. Platí to? Kdyby se něco změnilo, stačí mi napsat.";
    }
}
