<?php

namespace App\Domain\Conversation\Blocks;

use App\Domain\Ai\Schemas\StrictSchema;

/**
 * Společné části schémat bloků s kalendářem (den, týden, měsíc, volno, návštěvy), aby termín
 * a čas vypadaly ve všech blocích stejně. Časy jsou ISO 8601 s posunem pásma firmy, dny
 * `YYYY-MM-DD` v pásmu firmy. Objekty staví {@see StrictSchema} (všechny vlastnosti povinné,
 * nic navíc). Část termínu z kalendáře nese celé i krátké jméno; pro model a pro blok se z ní
 * vezme každému jiné.
 */
final class ScheduleSlots
{
    /** Den firmy. */
    public const string DATE = '{"type":"string","pattern":"^\\\\d{4}-\\\\d{2}-\\\\d{2}$"}';

    /** Okamžik s posunem pásma firmy. */
    public const string TIME = '{"type":"string"}';

    /** Časové okno `[start, end)`. */
    public static function window(): string
    {
        return StrictSchema::objectJson(['start' => self::TIME, 'end' => self::TIME]);
    }

    /**
     * Seznam částí termínů v kalendáři; část má kdy, druh (zaměření, práce), stav (čeká,
     * domluveno), zákazníka a zakázku.
     */
    public static function appointments(): string
    {
        return '{"type":"array","items":'.StrictSchema::objectJson([
            'appointment_id' => '{"type":"string"}', 'start' => self::TIME, 'end' => self::TIME,
            'kind' => '{"type":"string"}', 'state' => '{"type":"string"}',
            'customer' => '{"type":["string","null"]}', 'job' => '{"type":"string"}',
        ]).'}';
    }

    /**
     * Části termínů pro model: celé jméno zákazníka, krátké je pro něj zbytečný kontext.
     *
     * @param  list<array<string, mixed>>  $parts
     * @return list<array<string, mixed>>
     */
    public static function forModel(array $parts): array
    {
        return array_map(fn (array $part): array => array_diff_key($part, ['customer_short' => true]), $parts);
    }

    /**
     * Části termínů pro blok: krátké jméno zákazníka, a dokud chybí, celé (CONTEXT: Tvary jména).
     *
     * @param  list<array<string, mixed>>  $parts
     * @return list<array<string, mixed>>
     */
    public static function forBlock(array $parts): array
    {
        return self::forModel(array_map(fn (array $part): array => [...$part, 'customer' => $part['customer_short'] ?? $part['customer']], $parts));
    }
}
