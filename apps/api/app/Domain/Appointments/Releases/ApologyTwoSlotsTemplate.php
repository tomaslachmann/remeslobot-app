<?php

namespace App\Domain\Appointments\Releases;

use App\Domain\Appointments\Templates\AlternativeTimes;
use App\Domain\Appointments\Templates\AppointmentTime;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;
use App\Support\Time\SpokenTime;
use Carbon\CarbonImmutable;

/**
 * Omluva a dva jiné volné časy po uvolnění termínu (#41, #230; #27 bod 8: „Uvolnit hned + Bára
 * nabídne časy“; zakladatel 5. 11. 2026: „Omluva se dvěma časy sama (Recommended)“). Pevný text
 * z kódu, uvolněný čas z tvrzení {@see AppointmentTime} a oba nabízené časy z tvrzení
 * {@see AlternativeTimes}, které skládá odesílatel z kalendáře. Proč termín nevyšel (prohraná
 * srážka, nepotvrzený termín), text neříká.
 *
 * Nabídka není domluva: text se ptá, který čas se hodí, a nic nepotvrzuje; termín vznikne až po
 * potvrzení. Proto patří mezi neutrální šablony ({@see area()}).
 *
 * Drží se okna firmy (výchozí) a platí do začátku dřívějšího z nabízených časů.
 *
 * TODO(#231): `AlternativeSlots` vrací 0–2 časy; co zákazníkovi poslat, když dva jiné časy nejsou
 * (hlavně po slibu ze `still_confirming`), rozhodne #231.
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

    public function requires(): array
    {
        return [AlternativeTimes::class, AppointmentTime::class];
    }

    public function validUntil(TemplateClaims $claims): CarbonImmutable
    {
        return $claims->get(AlternativeTimes::class)->earliest();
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
