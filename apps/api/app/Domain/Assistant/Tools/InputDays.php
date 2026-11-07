<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Ai\ToolCall;
use App\Support\Time\LocalDate;
use InvalidArgumentException;

/**
 * Dny ve vstupu nástroje parťáka: schéma dne, den z pole vstupu a období od–do s limitem délky.
 * Jediné místo té kontroly pro nástroje, které čtou kalendář (rozhovor s řemeslníkem i se zákazníkem).
 */
final readonly class InputDays
{
    /** Schéma dne ve vstupu nástroje. */
    public const string DATE_SCHEMA = '{"type":"string","pattern":"^\\\\d{4}-\\\\d{2}-\\\\d{2}$","description":"Den YYYY-MM-DD."}';

    /** Výsledek pro model, když den ve vstupu v kalendáři není. */
    public const string INVALID_DATE = 'Takový den v kalendáři není. Pošli den jako YYYY-MM-DD.';

    /** Na kolik dní nejvýš se volno hledá (moje volba, implementace). */
    public const int MAX_DAYS = 31;

    /** Výsledek pro model, když je období obrácené nebo delší než {@see self::MAX_DAYS}. */
    public const string INVALID_RANGE = 'Volno hledám ve dnech od–do, nejvýš '.self::MAX_DAYS.' dní. Zkus kratší rozsah.';

    private function __construct(
        public LocalDate $from,
        public LocalDate $to,
    ) {}

    /** Den z pole `$field` vstupu, nebo `null`, když takový den v kalendáři není. */
    public static function date(ToolCall $call, string $field): ?LocalDate
    {
        try {
            return LocalDate::fromString(is_string($call->input[$field] ?? null) ? $call->input[$field] : '');
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /** Období z polí `from` a `to` vstupu, nebo instruktivní chyba pro model. */
    public static function range(ToolCall $call): self|string
    {
        $from = self::date($call, 'from');
        $to = self::date($call, 'to');
        if ($from === null || $to === null) {
            return self::INVALID_DATE;
        }
        if ($to->compare($from) < 0 || ($to->utcMidnight() - $from->utcMidnight()) / 86400 >= self::MAX_DAYS) {
            return self::INVALID_RANGE;
        }

        return new self($from, $to);
    }
}
