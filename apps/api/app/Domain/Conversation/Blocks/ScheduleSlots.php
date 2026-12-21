<?php

namespace App\Domain\Conversation\Blocks;

use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Calendar\WindowExtent;
use App\Support\Text\Shortened;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\SpokenTime;
use Closure;

/**
 * Společné části schémat bloků s kalendářem (den, týden, měsíc, volno, návštěvy), aby termín
 * a čas vypadaly ve všech blocích stejně. Časy jsou ISO 8601 s posunem pásma firmy, dny
 * `YYYY-MM-DD` v pásmu firmy. Objekty staví {@see StrictSchema} (všechny vlastnosti povinné,
 * nic navíc), volitelné je jen to, co starší bloky nemají ({@see self::withOptional()}). Část termínu
 * z kalendáře nese celé i krátké jméno; model dostane jen celé, blok obě.
 */
final class ScheduleSlots
{
    /** Den firmy. */
    public const string DATE = '{"type":"string","pattern":"^\\\\d{4}-\\\\d{2}-\\\\d{2}$"}';

    /** Okamžik s posunem pásma firmy. */
    public const string TIME = '{"type":"string"}';

    /** @return array<string, string> Povinné vlastnosti části termínu, schéma každé v JSON. */
    private static function part(): array
    {
        return [
            'appointment_id' => '{"type":"string"}', 'start' => self::TIME, 'end' => self::TIME,
            'kind' => '{"type":"string"}',
            'state' => json_encode(['type' => 'string', 'enum' => array_column(AppointmentState::cases(), 'value')], JSON_THROW_ON_ERROR),
            'customer' => '{"type":["string","null"]}', 'job' => '{"type":"string"}',
        ];
    }

    /** Kolik položek seznamu a kolik znaků textu nese výtah bloku v historii (moje volba, #806). */
    private const int BRIEF_ITEMS = 10;

    private const int BRIEF_TEXT = 80;

    /** Co z položky řemeslník v bloku vidí; ID a krátké jméno výtah nenese. */
    private const array BRIEF_FIELDS = ['start' => true, 'end' => true, 'kind' => true, 'state' => true, 'customer' => true, 'job' => true];

    /**
     * Co má část termínu v blocích kalendáře a návštěv navíc a model to nedostává (#602): krátké jméno, čí
     * termín je (ID zákazníka a jeho iniciála od modelu: barva člověka a avatar) a místo realizace zakázky.
     * Všechno volitelné: část to mít nemusí a starší bloky to nemají.
     */
    private const array PART_EXTRAS = ['customer_short' => '{"type":"string"}', 'person_id' => '{"type":"string"}', 'initial' => '{"type":"string"}', 'place' => '{"type":"string"}'];

    /**
     * Volné okno `[start, end)`; `extent` říká, jakou část pracovního dne zabírá ({@see WindowExtent}, #602),
     * starší bloky ho nemají.
     */
    public static function window(): string
    {
        return self::withOptional(['start' => self::TIME, 'end' => self::TIME], ['extent' => json_encode(['type' => 'string', 'enum' => array_column(WindowExtent::cases(), 'value')], JSON_THROW_ON_ERROR)]);
    }

    /** Seznam volných oken. */
    public static function windows(): string
    {
        return '{"type":"array","items":'.self::window().'}';
    }

    /**
     * Seznam částí termínů v kalendáři; část má kdy, druh (zaměření, práce), stav (čeká,
     * domluveno), zákazníka, případně jeho krátké jméno, a zakázku.
     */
    public static function appointments(): string
    {
        return '{"type":"array","items":'.self::withOptional(self::part(), ['customer_short' => self::PART_EXTRAS['customer_short']]).'}';
    }

    /** Části termínů v blocích kalendáře a návštěv: navíc smí nést {@see self::PART_EXTRAS}. */
    public static function calendarParts(): string
    {
        return '{"type":"array","items":'.self::withOptional(self::part(), self::PART_EXTRAS).'}';
    }

    /**
     * Objekt jako ze {@see StrictSchema} s povinnými `$required`, navíc s volitelnými `$optional`.
     *
     * @param  array<string, string>  $required  schéma každé povinné vlastnosti v JSON
     * @param  array<string, string>  $optional  schéma každé volitelné vlastnosti v JSON
     */
    public static function withOptional(array $required, array $optional): string
    {
        /** @var object{properties: \stdClass} $schema */
        $schema = json_decode(StrictSchema::objectJson($required), flags: JSON_THROW_ON_ERROR);
        foreach ($optional as $name => $json) {
            $schema->properties->{$name} = json_decode($json, flags: JSON_THROW_ON_ERROR);
        }

        return json_encode($schema, StrictSchema::JSON_FLAGS);
    }

    /**
     * Části termínů pro model: celé jméno zákazníka; krátké jméno a to, co má navíc jen blok
     * ({@see self::PART_EXTRAS}), je ve výsledku nástroje zbytečný kontext. U každé `weekday`, aby den
     * v týdnu model nepočítal z data ({@see self::withWeekday()}).
     *
     * @param  list<array<string, mixed>>  $parts
     * @return list<array<string, mixed>>
     */
    public static function forModel(array $parts): array
    {
        return self::withWeekday(array_map(fn (array $part): array => array_diff_key($part, self::PART_EXTRAS), $parts));
    }

    /**
     * Položky s časem `start` (části termínů, volná okna) doplněné o `weekday`, český den v týdnu
     * podle zápisu začátku s posunem pásma firmy (přelom měsíce i změna času se počítají z toho
     * posunu, ne z UTC). Jen pro model: bloky mají schéma bez něj. Položka bez platného času zůstane.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  string  $field  pole se začátkem (záznamy kalendáře ho mají `starts_at`)
     * @return list<array<string, mixed>>
     */
    public static function withWeekday(array $items, string $field = 'start'): array
    {
        return array_map(fn (array $item): array => [...$item, ...self::weekdayOf($item, 'weekday', $field)], $items);
    }

    /**
     * Části termínů pro blok: celé jméno zákazníka a z {@see self::PART_EXTRAS} to, co část má.
     *
     * @param  list<array<string, mixed>>  $parts
     * @return list<array<string, mixed>>
     */
    public static function forBlock(array $parts): array
    {
        return array_map(fn (array $part): array => self::withoutMissing($part, array_keys(self::PART_EXTRAS)), $parts);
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
    private static function weekdayOf(array $item, string $key, string $field = 'start'): array
    {
        $start = IsoTimeRange::instant($item[$field] ?? null);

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
        return self::withoutMissing($slots, ['customer_short']);
    }

    /**
     * Sloty bez volitelných `$optional`, které hodnotu nemají: volitelný slot v bloku buď je, nebo chybí.
     *
     * @param  array<string, mixed>  $slots
     * @param  list<string>  $optional
     * @return array<string, mixed>
     */
    public static function withoutMissing(array $slots, array $optional): array
    {
        return array_filter($slots, fn (mixed $value, string $key) => $value !== null || ! in_array($key, $optional, true), ARRAY_FILTER_USE_BOTH);
    }
}
