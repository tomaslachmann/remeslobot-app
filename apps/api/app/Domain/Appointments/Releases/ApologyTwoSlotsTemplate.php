<?php

namespace App\Domain\Appointments\Releases;

use App\Domain\Appointments\Templates\AlternativeTimes;
use App\Domain\Appointments\Templates\AppointmentTime;
use App\Domain\Appointments\Templates\SlotsMember;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\AppointmentsArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;
use App\Support\Time\SpokenTime;
use Carbon\CarbonImmutable;

/**
 * Omluva a dva jiné volné časy po uvolnění termínu (#41, #230; #27 bod 8: „Uvolnit hned + Bára
 * nabídne časy“; zakladatel 5. 11. 2026: „Omluva se dvěma časy sama (Recommended)“). Pevný text
 * z kódu, uvolněný čas z tvrzení {@see AppointmentTime} a oba nabízené časy z tvrzení
 * {@see AlternativeTimes}, které skládá odesílatel z kalendáře člena z tvrzení {@see SlotsMember}
 * (do textu nejde, jen do řádku zprávy pro přeověření). Proč termín nevyšel (prohraná
 * srážka, nepotvrzený termín), text neříká.
 *
 * Nabídka není domluva: text se ptá, který čas se hodí, a nic nepotvrzuje; termín vznikne až po
 * potvrzení. Proto patří mezi neutrální šablony ({@see area()}).
 *
 * Drží se okna firmy (výchozí) a platí do začátku dřívějšího z nabízených časů.
 *
 * Když dva jiné časy nejsou (`AlternativeSlots` vrací 0–2), posílá myšlení {@see ApologyNoSlotsTemplate} (#231 část 4).
 */
final readonly class ApologyTwoSlotsTemplate extends MessageTemplate
{
    public const string NAME = 'apology_two_slots';

    public function name(): string
    {
        return self::NAME;
    }

    /** Nabídka dvou časů není domluva, šablona je neutrální (#227, zakladatel 5. 11. 2026: „Omluva se dvěma časy sama (Recommended)“). */
    public function area(): ?string
    {
        return null;
    }

    /** Je o termínech: drží ji zákaz zahajovat zprávy o termínech (#260). */
    public function topic(): string
    {
        return AppointmentsArea::class;
    }

    public function requires(): array
    {
        return [AlternativeTimes::class, AppointmentTime::class, SlotsMember::class];
    }

    public function validUntil(TemplateClaims $claims): CarbonImmutable
    {
        return $claims->get(AlternativeTimes::class)->earliest();
    }

    /**
     * Nabízené časy a člena, v jehož kalendáři jsou, nese řádek zprávy: přeověření je před odesláním ověří v kalendáři
     * (review #1349 S2 a kolo 3 L1).
     */
    public function recorded(TemplateClaims $claims): array
    {
        return [$claims->get(AlternativeTimes::class)->recorded(), $claims->get(SlotsMember::class)->recorded()];
    }

    public function text(TemplateClaims $claims, AssistantPersona $persona): string
    {
        $released = $claims->get(AppointmentTime::class);
        $times = $claims->get(AlternativeTimes::class);
        $timezone = $times->timezone();
        $first = SpokenTime::on($times->first, $timezone);
        $second = SpokenTime::on($times->second, $timezone);

        // Pozdrav přidá až převzetí (#720).
        return 'Omlouvám se, termín '.SpokenTime::on($released->startsAt, $released->timezone())." nakonec nevyjde. Můžu vám nabídnout jiný čas: {$first}, nebo {$second}. Napište mi, který se vám hodí.";
    }
}
