<?php

namespace App\Domain\Assistant\RepeatedCalls;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\ToolOutcome;

/**
 * Otisk strukturovaného vstupu a výsledku volání nástroje (#1275). Porovnává se struktura, ne věty (ADR 0041):
 * pořadí klíčů objektu nehraje roli, pořadí položek seznamu ano. Krok tahu nese jen otisk, ne kopii vstupu
 * ani výsledku (ADR 0040).
 */
final class Fingerprint
{
    public static function input(ToolCall $call): string
    {
        return hash('sha256', json_encode(self::sorted($call->input), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** Výsledek se pozná podle textu pro model a příznaku chyby; blok paměti, který se k němu přikládá, do něj nepatří. */
    public static function result(ToolOutcome $outcome): string
    {
        return hash('sha256', ($outcome->isError ? 'error' : 'ok')."\n".$outcome->text);
    }

    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $sorted = array_map(self::sorted(...), $value);

        if (! array_is_list($sorted)) {
            ksort($sorted, SORT_STRING);
        }

        return $sorted;
    }
}
