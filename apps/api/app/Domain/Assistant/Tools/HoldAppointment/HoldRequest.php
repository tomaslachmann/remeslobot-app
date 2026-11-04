<?php

namespace App\Domain\Assistant\Tools\HoldAppointment;

use App\Domain\Calendar\AppointmentKind;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Vstup nástroje podržení, jak ho poslal model (schéma ověřil port, strict): druh termínu
 * z registru druhů, části termínu, otevřená zakázka zákazníka, ke které žádost patří (`null` =
 * nová poptávka), a název nové poptávky. Zákazníka ani subjekt vstup nemá: dává je tah.
 */
final readonly class HoldRequest
{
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
     * Vstup volání, nebo instruktivní chyba pro model (čas, který nejde přečíst, nová poptávka
     * bez názvu).
     *
     * @param  array<string, mixed>  $input
     */
    public static function of(array $input): self|string
    {
        $kind = AppointmentKind::tryFrom(is_string($input['kind'] ?? null) ? $input['kind'] : '');
        $parts = self::parts($input['parts'] ?? null);
        $jobId = is_string($input['job_id'] ?? null) && $input['job_id'] !== '' ? $input['job_id'] : null;
        $title = is_string($input['title'] ?? null) ? trim($input['title']) : '';

        return match (true) {
            $kind === null => 'Neznámý druh termínu. Nic se nepodrželo.',
            $parts === null => 'Části termínu potřebují začátek a konec v ISO 8601 s posunem, začátek před koncem. Nic se nepodrželo; oprav čas a zavolej nástroj znovu.',
            $jobId === null && $title === '' => 'Nová poptávka potřebuje název (title). Nic se nepodrželo; doplň ho, nebo pošli job_id otevřené zakázky.',
            default => new self($kind, $parts, $jobId, $title === '' ? null : $title),
        };
    }

    /** @return non-empty-list<TimeRange>|null */
    private static function parts(mixed $parts): ?array
    {
        if (! is_array($parts) || $parts === [] || ! array_is_list($parts)) {
            return null;
        }
        $ranges = [];
        foreach ($parts as $part) {
            $start = self::instant(is_array($part) ? $part['starts_at'] ?? null : null);
            $end = self::instant(is_array($part) ? $part['ends_at'] ?? null : null);
            if ($start === null || $end === null || $start >= $end) {
                return null;
            }
            $ranges[] = new TimeRange($start, $end);
        }

        return $ranges;
    }

    private static function instant(mixed $value): ?CarbonImmutable
    {
        try {
            $instant = is_string($value) ? CarbonImmutable::createFromFormat(DATE_ATOM, $value) : null;
        } catch (Throwable) {
            return null;
        }

        return $instant instanceof CarbonImmutable ? $instant : null;
    }
}
