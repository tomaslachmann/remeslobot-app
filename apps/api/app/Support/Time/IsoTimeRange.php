<?php

namespace App\Support\Time;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Throwable;

/**
 * Časový interval jako pole `{"starts_at": …, "ends_at": …}` v ISO 8601 s posunem: tvar času
 * v obsahu otázek (jiné časy u srážky) i ve vstupu a výsledku nástrojů parťáka (části termínu,
 * volné časy). Jediné místo převodu tam i zpět, i pro jednotlivý okamžik v pásmu firmy.
 */
final class IsoTimeRange
{
    /**
     * Pole s posunem pásma `$timezone`: pro čas, který aplikace ukazuje tak, jak je napsaný.
     *
     * @return array{starts_at: string, ends_at: string}
     */
    public static function toFieldsIn(TimeRange $range, Timezone $timezone): array
    {
        return ['starts_at' => self::instantIn($range->start, $timezone), 'ends_at' => self::instantIn($range->end, $timezone)];
    }

    /** Okamžik v ISO 8601 s posunem pásma `$timezone`, stejně jako konce v {@see self::toFieldsIn()}. */
    public static function instantIn(DateTimeInterface $instant, Timezone $timezone): string
    {
        return CarbonImmutable::instance($instant)->setTimezone($timezone->name)->format(DATE_ATOM);
    }

    /**
     * Interval z pole `{"starts_at", "ends_at"}`, nebo `null`, když pole chybí, čas není
     * ISO 8601 s posunem nebo začátek není před koncem. Pole navíc neověřuje (volající).
     */
    public static function fromFields(mixed $fields): ?TimeRange
    {
        if (! is_array($fields)) {
            return null;
        }
        $start = self::instant($fields['starts_at'] ?? null);
        $end = self::instant($fields['ends_at'] ?? null);

        return $start !== null && $end !== null && $start < $end ? new TimeRange($start, $end) : null;
    }

    /**
     * Neprázdný seznam intervalů z polí `[{"starts_at", "ends_at"}, …]` (části termínu), nebo `null`,
     * když to seznam není, je prázdný, nebo některé pole neprojde {@see self::fromFields()}.
     *
     * @return non-empty-list<TimeRange>|null
     */
    public static function listFromFields(mixed $list): ?array
    {
        if (! is_array($list) || $list === [] || ! array_is_list($list)) {
            return null;
        }
        $ranges = [];
        foreach ($list as $fields) {
            $range = self::fromFields($fields);
            if ($range === null) {
                return null;
            }
            $ranges[] = $range;
        }

        return $ranges;
    }

    public static function instant(mixed $value): ?CarbonImmutable
    {
        try {
            $instant = is_string($value) ? CarbonImmutable::createFromFormat(DATE_ATOM, $value) : null;
        } catch (Throwable) {
            return null;
        }

        return $instant instanceof CarbonImmutable ? $instant : null;
    }
}
