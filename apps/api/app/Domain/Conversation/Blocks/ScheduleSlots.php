<?php

namespace App\Domain\Conversation\Blocks;

use App\Domain\Ai\Schemas\StrictSchema;
use App\Support\Text\Shortened;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\SpokenTime;
use Closure;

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
     * Části termínů pro model: celé jméno zákazníka, krátké je ve výsledku nástroje zbytečný kontext;
     * u každé `weekday`, aby den v týdnu model nepočítal z data ({@see self::withWeekday()}).
     *
     * @param  list<array<string, mixed>>  $parts
     * @return list<array<string, mixed>>
     */
    public static function forModel(array $parts): array
    {
        return self::withWeekday(array_map(fn (array $part): array => array_diff_key($part, ['customer_short' => true]), $parts));
    }

    /**
     * Položky s časem `start` (části termínů, volná okna) doplněné o `weekday`, český den v týdnu
     * podle zápisu začátku s posunem pásma firmy (přelom měsíce i změna času se počítají z toho
     * posunu, ne z UTC). Jen pro model: bloky mají schéma bez něj. Položka bez platného času zůstane.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    public static function withWeekday(array $items): array
    {
        return array_map(fn (array $item): array => [...$item, ...self::weekdayOf($item, 'weekday')], $items);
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
        return self::briefWith($slots, $keep, $list, fn (array $briefs): array => $briefs);
    }

    /**
     * Výtah seznamu, který Bára řemeslníkovi ukázala v pořadí: {@see self::brief()} a u každé položky
     * pořadí `n` od 1 a `day`, český den v týdnu, aby věděla, co bylo „to třetí“. Oboje plyne z bloku.
     * Den je ze zápisu začátku s posunem, se kterým ho řemeslník v bloku vidí (pásmo firmy, ne UTC);
     * zápis bez platného času den nemá. Měsíc to nepoužívá: ukazuje mřížku dnů, položky v pořadí nevidí.
     * Týden má řádky po dnech, proto {@see self::dayRowsBrief()}.
     *
     * @param  array<string, mixed>  $slots  sloty bloku; starý blok nemusí mít všechny
     * @param  list<string>  $keep  sloty, které výtah přebírá vedle seznamu
     * @return array<string, mixed>
     */
    public static function orderedBrief(array $slots, array $keep, string $list): array
    {
        return self::briefWith($slots, $keep, $list, fn (array $briefs): array => array_map(
            fn (array $item, int $index): array => ['n' => $index + 1, ...self::weekdayOf($item, 'day'), ...$item],
            $briefs,
            array_keys($briefs),
        ));
    }

    /**
     * Výtah seznamu, který řemeslník vidí po dnech, jeden řádek na den se jmény za sebou: `n` je pořadí
     * řádku mezi dny, které něco mají, takže termíny téhož dne mají stejné `n`; „to třetí“ je třetí
     * řádek. Položka bez platného času do žádného dne nepatří, `n` ani `day` nemá.
     *
     * @param  array<string, mixed>  $slots  sloty bloku; starý blok nemusí mít všechny
     * @param  list<string>  $keep  sloty, které výtah přebírá vedle seznamu
     * @return array<string, mixed>
     */
    public static function dayRowsBrief(array $slots, array $keep, string $list): array
    {
        return self::briefWith($slots, $keep, $list, function (array $briefs): array {
            $dates = array_unique(array_filter(array_map(self::dateOf(...), $briefs), is_string(...)));
            sort($dates);
            $rows = array_flip($dates);

            return array_map(function (array $item) use ($rows): array {
                $date = self::dateOf($item);

                return [...($date === null ? [] : ['n' => $rows[$date] + 1]), ...self::weekdayOf($item, 'day'), ...$item];
            }, $briefs);
        });
    }

    /**
     * @param  array<string, mixed>  $slots
     * @param  list<string>  $keep
     * @param  Closure(list<array<array-key, mixed>>): list<array<array-key, mixed>>  $shown  položky výtahu, jak je Bára ukázala
     * @return array<string, mixed>
     */
    private static function briefWith(array $slots, array $keep, string $list, Closure $shown): array
    {
        $items = is_array($slots[$list] ?? null) ? array_values(array_filter($slots[$list], is_array(...))) : [];
        $omitted = count($items) - self::BRIEF_ITEMS;
        $briefs = array_map(self::briefItem(...), array_slice($items, 0, self::BRIEF_ITEMS));

        return [
            ...self::briefValues(array_intersect_key($slots, array_flip($keep))),
            $list => $shown($briefs),
            ...($omitted > 0 ? ['omitted' => $omitted] : []),
        ];
    }

    /**
     * Co z položky řemeslník vidí, v pořadí {@see self::BRIEF_FIELDS}: `jsonb` klíče přeřadí a začátek
     * má být před koncem, jak se čas čte.
     *
     * @param  array<array-key, mixed>  $item
     * @return array<array-key, mixed>
     */
    private static function briefItem(array $item): array
    {
        return self::briefValues(array_intersect_key(array_replace(self::BRIEF_FIELDS, $item), self::BRIEF_FIELDS, $item));
    }

    /**
     * Den položky ze strukturovaného zápisu začátku, jak ho čte mobil (`dateOf`); bez platného času nic.
     *
     * @param  array<array-key, mixed>  $item
     */
    private static function dateOf(array $item): ?string
    {
        $start = $item['start'] ?? null;

        return is_string($start) && IsoTimeRange::instant($start) !== null ? substr($start, 0, 10) : null;
    }

    /**
     * Den v týdnu položky pod klíčem `$key` (`day` ve výtahu, `weekday` pro model); jediné místo,
     * které ho z `start` počítá. Bez platného času prázdné pole.
     *
     * @param  array<array-key, mixed>  $item
     * @return array<string, string>
     */
    private static function weekdayOf(array $item, string $key): array
    {
        $start = IsoTimeRange::instant($item['start'] ?? null);

        return $start === null ? [] : [$key => SpokenTime::weekday($start)];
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
