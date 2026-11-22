<?php

namespace App\Domain\Appointments\Waiting;

use App\Domain\Appointments\Templates\AppointmentTime;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\People\Names\NameCase;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\AppointmentsArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;
use App\Support\Time\SpokenTime;
use Carbon\CarbonImmutable;

/**
 * „Ještě potvrzujeme, ozveme se do poledne“ (#41, #230): termín, který si zákazník podržel, pořád
 * čeká na řemeslníka a Bára se zákazníkovi ozve sama, že ho ověřuje a do kdy se ozve. Pevný text
 * z kódu, začátek termínu a lhůta na potvrzení z tvrzení {@see AppointmentTime}, zastupovaný člen
 * z persony (#1061). Kdy ji poslat, rozhoduje myslící tah (#231), ne šablona.
 *
 * Drží se okna firmy (výchozí): zpráva, kterou parťák zahajuje, v noci počká na ráno (#41: „čeká na
 * konec tichých hodin, st 8:00“). Platí do lhůty na potvrzení: po ní se termín uvolní a „ještě
 * ověřuju“ už neplatí. Termín čekající na řemeslníka lhůtu má vždy; bez ní šablona čas neslibuje.
 *
 * TODO(#231): slib „Ozvu se vám nejpozději …“ musí držet myslící tah: po odeslané šabloně
 * `appointment.released(expired)` zákazníkovi napíše, ne „nic“, i když `AlternativeSlots`
 * nevrátí dva jiné časy pro `apology_two_slots`; co poslat pak, rozhodne #231. Ta odpověď musí odejít
 * nejpozději ve slíbený čas: když okno firmy lhůtu nepokrývá (lhůta večer, tiché hodiny), myslící
 * tah tuhle šablonu se slibem času neposílá, nebo pošle variantu bez lhůty (`confirmBy = null`).
 */
final readonly class StillConfirmingTemplate extends MessageTemplate
{
    public const string NAME = 'still_confirming';

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Slibuje, že se řemeslník k termínu ozve do daného času: oblast termínů (#227, ticket řádky 4 a 9).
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

    public function validUntil(TemplateClaims $claims): ?CarbonImmutable
    {
        return $claims->get(AppointmentTime::class)->confirmBy;
    }

    public function text(TemplateClaims $claims, AssistantPersona $persona): string
    {
        $time = $claims->get(AppointmentTime::class);
        $timezone = $time->timezone();
        $with = $persona->principal()->in(NameCase::Instrumental);
        $reply = $time->confirmBy === null ? ', jakmile to bude jisté' : ' nejpozději '.SpokenTime::on($time->confirmBy, $timezone);

        // Pozdrav přidá až převzetí (#720).
        return 'Termín '.SpokenTime::on($time->startsAt, $timezone)." pro vás pořád ověřuju s {$with}. Ozvu se vám{$reply}.";
    }
}
