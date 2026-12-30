<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures;

use App\Domain\Evals\Cases\Shape;
use App\Domain\Units\Unit;

/**
 * Řádky nabídky a faktury ze seedu, jak je píšou `fixtures.quotes` i `fixtures.invoices`: `price` je cena za jednotku
 * v haléřích, bez `quantity` a `unit` je to celek za úkol.
 */
final class PricedLines
{
    /**
     * @return non-empty-list<array{name: string, quantity: string, unit: Unit, price: int}>
     */
    public static function parse(mixed $config, string $field): array
    {
        $lines = array_map(function (mixed $value) use ($field): array {
            $line = Shape::map($value, $field, ['name', 'quantity', 'unit', 'price']);
            $unit = Shape::optionalString($line['unit'] ?? null, "{$field}.unit", Unit::LumpSum->value);

            return [
                'name' => Shape::string($line['name'] ?? null, "{$field}.name"),
                'quantity' => (string) Shape::int($line['quantity'] ?? null, "{$field}.quantity", 1, 1),
                'unit' => Unit::tryFrom($unit) ?? throw Shape::invalid("{$field}.unit", $unit, implode(', ', array_column(Unit::cases(), 'value'))),
                'price' => Shape::int($line['price'] ?? null, "{$field}.price", 1) ?? throw Shape::invalid("{$field}.price", null, 'kladná cena v haléřích'),
            ];
        }, Shape::list($config, $field, allowEmpty: false));

        return $lines === [] ? throw Shape::invalid($field, $config, 'aspoň jeden řádek') : $lines;
    }
}
