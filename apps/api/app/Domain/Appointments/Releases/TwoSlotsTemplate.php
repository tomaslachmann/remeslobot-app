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
 * Zpráva po uvolněném termínu, která nabízí dva jiné volné časy (#231): pevný text z kódu, uvolněný čas z tvrzení
 * {@see AppointmentTime} a oba nabízené časy z tvrzení {@see AlternativeTimes}, které skládá odesílatel z kalendáře člena
 * z tvrzení {@see SlotsMember} (do textu nejde, jen do řádku zprávy pro přeověření). Proč termín skončil, řekne začátkem
 * šablona ({@see self::opening()}).
 *
 * Nabídka není domluva: text se ptá, který čas se hodí, a nic nepotvrzuje; termín vznikne až po potvrzení. Proto patří
 * mezi neutrální šablony ({@see area()}).
 *
 * Drží se okna firmy (výchozí) a platí do začátku dřívějšího z nabízených časů.
 */
abstract readonly class TwoSlotsTemplate extends MessageTemplate
{
    /** Věta o uvolněném termínu `$released` („ve středu 11. listopadu v 8:00“) i s tečkou. */
    abstract protected function opening(string $released, AssistantPersona $persona): string;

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
        return $this->opening(SpokenTime::on($released->startsAt, $released->timezone()), $persona)." Můžu vám nabídnout jiný čas: {$first}, nebo {$second}. Napište mi, který se vám hodí.";
    }
}
