<?php

namespace App\Domain\Assistant\FollowUp\LeftWaiting\OriginalStands;

use App\Domain\Appointments\Templates\AppointmentTime;
use App\Domain\Assistant\FollowUp\LeftWaiting\CustomerLeftWaiting;
use App\Domain\Assistant\FollowUp\LeftWaiting\PrincipalWillReplyTemplate;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\Outbound\TemplateAreas\Messages\MessagesArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;
use App\Support\Time\SpokenTime;
use Carbon\CarbonImmutable;

/**
 * Zákazník chtěl domluvený termín přesunout (#1605) a nový čas nevyšel: řemeslník přesun odmítl, nebo ho nepotvrdil do
 * lhůty. Zákazník se dozví, že původní termín platí dál a řemeslník se mu ozve sám (review #1779, S2). Pevný text z kódu,
 * čas je začátek původního termínu z tvrzení {@see AppointmentTime} (z databáze, v pásmu firmy), model se ho nedotkne.
 * Druhá věta je táž jako v šabloně „ozve se vám sám“ ({@see PrincipalWillReplyTemplate}), jméno a rod nese persona.
 *
 * Posílá ji {@see CustomerLeftWaiting} místo „ozve se vám sám“, když karta skončila u žádosti o přesun, jejíž původní
 * termín pořád platí; stejnou cestou, oknem i režimem „mluvím jen já“. Platí do začátku původního termínu: potom už nic
 * neříká.
 */
final readonly class OriginalStandsTemplate extends MessageTemplate
{
    public const string NAME = 'original_appointment_stands';

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Oblast zpráv výslovně (#1613): stejné zařazení jako dřív, kdy ho dávala výchozí hodnota `MessageTemplate::area()`.
     *
     * @return class-string<TemplateArea>
     */
    public function area(): string
    {
        return MessagesArea::class;
    }

    public function requires(): array
    {
        return [AppointmentTime::class];
    }

    public function validUntil(TemplateClaims $claims): CarbonImmutable
    {
        return $claims->get(AppointmentTime::class)->startsAt;
    }

    public function text(TemplateClaims $claims, AssistantPersona $persona): string
    {
        $time = $claims->get(AppointmentTime::class);
        $at = SpokenTime::on($time->startsAt, $time->timezone());

        return "Nový čas nevyšel, původní termín {$at} platí dál. ".(new PrincipalWillReplyTemplate)->text($claims, $persona);
    }
}
