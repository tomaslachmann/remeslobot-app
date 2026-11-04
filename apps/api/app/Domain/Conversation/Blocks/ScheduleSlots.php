<?php

namespace App\Domain\Conversation\Blocks;

/**
 * Společné části schémat bloků s kalendářem (den, týden, měsíc, volno, návštěvy), aby termín
 * a čas vypadaly ve všech blocích stejně. Časy jsou ISO 8601 s posunem pásma firmy, dny
 * `YYYY-MM-DD` v pásmu firmy.
 */
final class ScheduleSlots
{
    /** Den firmy. */
    public const string DATE = '{"type":"string","pattern":"^\\\\d{4}-\\\\d{2}-\\\\d{2}$"}';

    /** Okamžik s posunem pásma firmy. */
    public const string TIME = '{"type":"string"}';

    /** Časové okno `[start, end)`. */
    public const string WINDOW = '{"type":"object","properties":{"start":'.self::TIME.',"end":'.self::TIME.'},'
        .'"required":["start","end"],"additionalProperties":false}';

    /**
     * Část termínu v kalendáři: kdy, druh (zaměření, práce), stav (čeká, domluveno), zákazník
     * a zakázka.
     */
    public const string APPOINTMENT = '{"type":"object","properties":{'
        .'"appointment_id":{"type":"string"},"start":'.self::TIME.',"end":'.self::TIME.','
        .'"kind":{"type":"string"},"state":{"type":"string"},'
        .'"customer":{"type":["string","null"]},"job":{"type":"string"}},'
        .'"required":["appointment_id","start","end","kind","state","customer","job"],"additionalProperties":false}';

    /** Seznam částí termínů. */
    public const string APPOINTMENTS = '{"type":"array","items":'.self::APPOINTMENT.'}';

    /**
     * Schéma objektu slotů s vlastnostmi `$properties` (všechny povinné, nic navíc).
     *
     * @param  array<string, string>  $properties  schéma každé vlastnosti
     */
    public static function object(array $properties): string
    {
        $fields = implode(',', array_map(fn (string $name, string $schema) => json_encode($name).':'.$schema, array_keys($properties), $properties));

        return '{"type":"object","properties":{'.$fields.'},"required":'.json_encode(array_keys($properties)).',"additionalProperties":false}';
    }
}
