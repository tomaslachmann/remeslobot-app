<?php

namespace App\Domain\Assistant\Tools\CreateAppointment;

use App\Domain\Assistant\Tools\EnquiryOfTurn\EnquiryOfTurn;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;

/**
 * Vstup nástroje podržení, jak ho poslal model (schéma ověřil port, strict): druh termínu
 * z registru druhů, části termínu, otevřená zakázka zákazníka, ke které žádost patří (`null` = jeho
 * jediná otevřená zakázka, nebo nová poptávka), a název nové poptávky. Zákazníka ani subjekt vstup nemá: dává je tah.
 */
final readonly class HoldRequest
{
    /** Zákazník nemá otevřenou zakázku a poptávka se bez názvu nezaloží ({@see EnquiryOfTurn}). */
    public const string NO_TITLE = 'Zákazník nemá otevřenou zakázku a nová poptávka potřebuje název (title). Nic se nepodrželo; doplň ho a zavolej nástroj znovu.';

    /**
     * @param  non-empty-list<TimeRange>  $parts
     */
    private function __construct(
        public AppointmentKind $kind,
        public array $parts,
        public ?string $jobId,
        public ?string $title,
    ) {}

    /**
     * Vstup volání, nebo instruktivní chyba pro model (čas, který nejde přečíst). Název chybí
     * jen tehdy, když se poptávka zakládá, a to pozná až sdílené místo poptávky.
     *
     * @param  array<string, mixed>  $input
     */
    public static function of(array $input): self|string
    {
        $kind = AppointmentKind::tryFrom(is_string($input['kind'] ?? null) ? $input['kind'] : '');
        $parts = IsoTimeRange::listFromFields($input['parts'] ?? null);
        $jobId = is_string($input['job_id'] ?? null) && $input['job_id'] !== '' ? $input['job_id'] : null;
        $title = TradesmanProfile::clean(is_string($input['title'] ?? null) ? $input['title'] : null) ?? '';

        return match (true) {
            $kind === null => 'Neznámý druh termínu. Nic se nepodrželo.',
            $parts === null => 'Části termínu potřebují začátek a konec v ISO 8601 s posunem, začátek před koncem. Nic se nepodrželo; oprav čas a zavolej nástroj znovu.',
            default => new self($kind, $parts, $jobId, $title === '' ? null : $title),
        };
    }
}
