<?php

namespace App\Domain\Costs\Receipts\Lines;

use App\Domain\Ai\LatinOnly;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Units\Money\MoneyInput;
use App\Domain\Units\Quantity\Quantity;
use App\Domain\Units\Unit;

/**
 * Položky účtenky, jak je přečetl model (#1463): výstupní schéma ({@see self::schema()}) a kontrola tvaru. Položky jsou
 * kandidátní podklad pro přeúčtování, ne řádky dokladu: kód nic nedopočítává (cenu za jednotku z celkové ani naopak)
 * a co neprojde mezemi, nezahodí potichu, ale nechá prázdné a označí jako nejasné, aby se Bára zeptala.
 * Text účtenky kód nečte (ADR 0041); jednotku vybírá model z pevných jednotek ceníku ({@see Unit}).
 *
 * @phpstan-type ReceiptLine array{position: int, name: ?string, quantity: ?string, unit: ?string, unit_price: ?int, total: ?int, unclear: list<string>}
 */
final readonly class ReceiptLinesReading
{
    /** Nejvýš tolik položek z jedné účtenky; delší výstup je nejspíš špatně přečtený a nepoužije se. */
    public const int MAX_LINES = 100;

    /** Údaje položky, které můžou zůstat nejasné. */
    public const array FIELDS = ['name', 'quantity', 'unit', 'unit_price', 'total'];

    /** Mez množství sloupce `numeric(12,3)`. */
    private const float MAX_QUANTITY = 999999999.999;

    /** @param list<ReceiptLine> $lines */
    private function __construct(public array $lines) {}

    public static function schema(): string
    {
        $nullable = fn (string $type, string $description): array => ['type' => [$type, 'null'], 'description' => $description];

        return json_encode(StrictSchema::object([
            'lines' => ['type' => 'array', 'description' => 'Nakoupené položky v pořadí, jak jsou na dokladu.', 'items' => StrictSchema::object([
                'name' => $nullable('string', 'Název položky, jak je na dokladu, latinkou; null, když ho nepřečteš jistě.'),
                'quantity' => $nullable('number', 'Množství, jak je na dokladu; null, když ho nepřečteš jistě.'),
                // Volitelný výčet jako u Routeru krystalizace: strukturovaný výstup nebere `enum` u `type` s víc typy.
                'unit' => ['anyOf' => [['type' => 'string', 'enum' => Unit::values(), 'description' => 'Jednotka množství; null, když na dokladu není nebo žádná nesedí.'], ['type' => 'null']]],
                'unit_price' => MoneyInput::schema('Cena za jednotku, jak je na dokladu, u slevy záporná; null, když ji nepřečteš jistě.', nullable: true),
                'total' => MoneyInput::schema('Cena položky celkem, jak je na dokladu, u slevy záporná; null, když ji nepřečteš jistě.', nullable: true),
            ])],
        ]), StrictSchema::JSON_FLAGS);
    }

    /**
     * Položky z výstupu podle schématu; `null`, když výstup schématu typově neodpovídá nebo má víc než
     * {@see self::MAX_LINES} položek. Údaj mimo meze je jen nejasný údaj té položky.
     *
     * @param  array<string, mixed>  $fields
     */
    public static function fromFields(array $fields): ?self
    {
        $lines = $fields['lines'] ?? null;
        if (! is_array($lines) || ! array_is_list($lines) || count($lines) > self::MAX_LINES) {
            return null;
        }
        $read = [];
        foreach ($lines as $index => $line) {
            if (! is_array($line) || ! self::typed($line)) {
                return null;
            }
            $read[] = self::line($index + 1, $line);
        }

        return new self($read);
    }

    /** @param array<mixed> $line */
    private static function typed(array $line): bool
    {
        $name = $line['name'] ?? null;
        $unit = $line['unit'] ?? null;

        return ($name === null || is_string($name)) && ($unit === null || is_string($unit));
    }

    /**
     * @param  array<mixed>  $line
     * @return ReceiptLine
     */
    private static function line(int $position, array $line): array
    {
        $name = is_string($line['name'] ?? null) ? trim($line['name']) : null;
        // Latinka všude (#1209) a název, který položka dokladu unese: jinak se Bára zeptá.
        $name = $name !== null && preg_match('/[\p{L}\p{N}]/u', $name) === 1 && mb_strlen($name) <= QuoteLine::NAME_LIMIT && LatinOnly::in($name) === null ? $name : null;
        $unit = Unit::tryFrom(is_string($line['unit'] ?? null) ? $line['unit'] : '')?->value;
        $values = [
            'name' => $name, 'quantity' => self::quantity($line['quantity'] ?? null), 'unit' => $unit,
            'unit_price' => self::amount($line['unit_price'] ?? null), 'total' => self::amount($line['total'] ?? null),
        ];

        return ['position' => $position, ...$values, 'unclear' => array_keys(array_filter($values, fn (mixed $value): bool => $value === null))];
    }

    /** Kladné množství ve tvaru sloupce `numeric(12,3)`; jinak `null`. */
    private static function quantity(mixed $value): ?string
    {
        if ((! is_int($value) && ! is_float($value)) || $value <= 0 || $value > self::MAX_QUANTITY || abs(round($value, 3) - $value) > 1e-9) {
            return null;
        }

        return (new Quantity($value))->decimal();
    }

    /**
     * Nenulová částka v nejmenší jednotce měny, v absolutní hodnotě v mezích nákladu; jinak `null`. Záporná je sleva
     * (rozhodnutí zakladatele 20. 12. 2026: sleva je položka se zápornou částkou); že řádek je sleva, pozná model.
     */
    private static function amount(mixed $value): ?int
    {
        if (! is_int($value) && ! is_float($value)) {
            return null;
        }
        $amount = MoneyInput::minorUnits(abs($value));

        return $amount !== null && RecordCost::acceptsAmounts($amount, null) ? ($value < 0 ? -$amount : $amount) : null;
    }
}
