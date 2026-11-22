<?php

namespace App\Domain\Appointments\Releases;

use App\Domain\Appointments\Templates\AppointmentTime;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\AppointmentsArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;
use App\Support\Time\SpokenTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Omluva bez jiných časů po uvolněném termínu (#231 část 4): termín nevyšel a dva jiné volné časy pro
 * {@see ApologyTwoSlotsTemplate} kalendář nemá, i po slibu „ještě ověřuju“ ze `still_confirming`. Rozhodnutí
 * orchestrátora 22. 11. 2026, čeká na potvrzení zakladatele: „neutrální omluva bez slibu času, ve smyslu ‚termín X
 * nakonec nevyjde, řemeslník se vám ozve s jiným časem‘; samostatnost stejně jako `apology_two_slots`“. Znění se po
 * potvrzení změní jen tady.
 *
 * Pevný text z kódu, uvolněný čas z tvrzení {@see AppointmentTime}, zastupovaný člen z persony (#1061). Neslibuje čas
 * ani lhůtu, proto patří mezi neutrální šablony ({@see area()}); proč termín nevyšel, neříká. Drží se okna firmy
 * (výchozí) a platí do začátku uvolněného termínu: potom „nakonec nevyjde“ zákazníkovi nic neřekne.
 *
 * TODO(#746): eval znění omluvy bez časů (nic neslibuje, ozve se řemeslník).
 */
final readonly class ApologyNoSlotsTemplate extends MessageTemplate
{
    public const string NAME = 'apology_no_slots';

    public function name(): string
    {
        return self::NAME;
    }

    /** Omluva bez času nic neslibuje ani nepotvrzuje, šablona je neutrální jako `apology_two_slots` (rozhodnutí orchestrátora). */
    public function area(): ?string
    {
        return null;
    }

    /** Je o termínu, který nevyšel: drží ji zákaz zahajovat zprávy o termínech (#260). */
    public function topic(): string
    {
        return AppointmentsArea::class;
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
        $released = $claims->get(AppointmentTime::class);
        $who = Str::ucfirst($persona->principal()->nominative);

        // Pozdrav přidá až převzetí (#720).
        return 'Omlouvám se, termín '.SpokenTime::on($released->startsAt, $released->timezone())." nakonec nevyjde. {$who} se vám ozve s jiným časem.";
    }
}
