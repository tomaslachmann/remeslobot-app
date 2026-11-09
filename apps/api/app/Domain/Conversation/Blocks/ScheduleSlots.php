<?php

namespace App\Domain\Conversation\Blocks;

use App\Domain\Ai\Schemas\StrictSchema;
use App\Support\Text\Shortened;

/**
 * Společné části schémat bloků s kalendářem (den, týden, měsíc, volno, návštěvy), aby termín
 * a čas vypadaly ve všech blocích stejně. Časy jsou ISO 8601 s posunem pásma firmy, dny
 * `YYYY-MM-DD` v pásmu firmy. Objekty staví {@see StrictSchema} (všechny vlastnosti povinné,
 * nic navíc), jen krátké jméno zákazníka je volitelné. Část termínu z kalendáře nese celé
 * i krátké jméno; model dostane jen celé, blok obě.
 */
final class ScheduleSlots
{
    /** Den firmy. */
    public const string DATE = '{"type":"string","pattern":"^\\\\d{4}-\\\\d{2}-\\\\d{2}$"}';

    /** Okamžik s posunem pásma firmy. */
    public const string TIME = '{"type":"string"}';

    /** Kolik položek seznamu a kolik znaků textu nese výtah bloku v historii (moje volba, #806). */
    private const int BRIEF_ITEMS = 10;

    private const int BRIEF_TEXT = 80;

    /** Co z položky řemeslník v bloku vidí; ID a krátké jméno výtah nenese. */
    private const array BRIEF_FIELDS = ['start' => true, 'end' => true, 'kind' => true, 'state' => true, 'customer' => true, 'job' => true];

    /** Časové okno `[start, end)`. */
    public static function window(): string
    {
        return StrictSchema::objectJson(['start' => self::TIME, 'end' => self::TIME]);
    }

    /**
     * Seznam částí termínů v kalendáři; část má kdy, druh (zaměření, práce), stav (čeká,
     * domluveno), zákazníka, případně jeho krátké jméno, a zakázku.
     */
    public static function appointments(): string
    {
        return '{"type":"array","items":'.self::withCustomerShort([
            'appointment_id' => '{"type":"string"}', 'start' => self::TIME, 'end' => self::TIME,
            'kind' => '{"type":"string"}', 'state' => '{"type":"string"}',
            'customer' => '{"type":["string","null"]}', 'job' => '{"type":"string"}',
        ]).'}';
    }

    /**
     * Objekt jako ze {@see StrictSchema}, navíc s volitelným `customer_short`: člověk krátké jméno
     * mít nemusí a starší bloky ho nemají.
     *
     * @param  array<string, string>  $properties  schéma každé povinné vlastnosti v JSON
     */
    public static function withCustomerShort(array $properties): string
    {
        /** @var object{properties: \stdClass} $schema */
        $schema = json_decode(StrictSchema::objectJson($properties), flags: JSON_THROW_ON_ERROR);
        $schema->properties->customer_short = (object) ['type' => 'string'];

        return json_encode($schema, StrictSchema::JSON_FLAGS);
    }

    /**
     * Části termínů pro model: celé jméno zákazníka, krátké je ve výsledku nástroje zbytečný kontext.
     *
     * @param  list<array<string, mixed>>  $parts
     * @return list<array<string, mixed>>
     */
    public static function forModel(array $parts): array
    {
        return array_map(fn (array $part): array => array_diff_key($part, ['customer_short' => true]), $parts);
    }

    /**
     * Části termínů pro blok: celé jméno zákazníka a krátké, když ho má.
     *
     * @param  list<array<string, mixed>>  $parts
     * @return list<array<string, mixed>>
     */
    public static function forBlock(array $parts): array
    {
        return array_map(self::withoutMissingShort(...), $parts);
    }

    /**
     * Výtah bloku pro historii (#806): vybrané sloty a začátek seznamu `$list` v pořadí bloku, aby
     * Bára věděla, co je „ten třetí termín“. Kolik položek se nevešlo, říká `omitted`. Nic se tu
     * neskládá ani nedopočítává, jsou to jen data bloku.
     *
     * TODO(#296): `conversation_entries.body.slots.*.customer` drží `display_name`, výtah ho posílá modelu a po #837 i do shrnutí; výmaz člověka ho musí vyprázdnit.
     *
     * @param  array<string, mixed>  $slots  sloty bloku; starý blok nemusí mít všechny
     * @param  list<string>  $keep  sloty, které výtah přebírá vedle seznamu
     * @return array<string, mixed>
     */
    public static function brief(array $slots, array $keep, string $list): array
    {
        $items = is_array($slots[$list] ?? null) ? array_values(array_filter($slots[$list], is_array(...))) : [];
        $omitted = count($items) - self::BRIEF_ITEMS;

        return [
            ...self::briefValues(array_intersect_key($slots, array_flip($keep))),
            $list => array_map(fn (array $item) => self::briefValues(array_intersect_key($item, self::BRIEF_FIELDS)), array_slice($items, 0, self::BRIEF_ITEMS)),
            ...($omitted > 0 ? ['omitted' => $omitted] : []),
        ];
    }

    /**
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $values
     * @return array<TKey, mixed> bez prázdných hodnot, texty se stropem
     */
    private static function briefValues(array $values): array
    {
        return array_filter(
            array_map(fn (mixed $value) => is_string($value) ? Shortened::to($value, self::BRIEF_TEXT) : $value, $values),
            fn (mixed $value) => $value !== null,
        );
    }

    /**
     * Sloty bloku bez `customer_short`, když člověk krátké jméno nemá.
     *
     * @param  array<string, mixed>  $slots
     * @return array<string, mixed>
     */
    public static function withoutMissingShort(array $slots): array
    {
        return array_filter($slots, fn (mixed $value, string $key) => $key !== 'customer_short' || $value !== null, ARRAY_FILTER_USE_BOTH);
    }
}
