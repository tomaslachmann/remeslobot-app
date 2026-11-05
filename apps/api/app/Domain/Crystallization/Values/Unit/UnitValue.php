<?php

namespace App\Domain\Crystallization\Values\Unit;

use App\Domain\Crystallization\Values\StructuredValue;
use App\Domain\Units\Unit;

/**
 * Jednotka množství. Běžné metry se nepoužívají, délky jsou v metrech (ADR 0042).
 */
final readonly class UnitValue extends StructuredValue
{
    public const string NAME = 'unit';

    public function name(): string
    {
        return self::NAME;
    }

    public function properties(): array
    {
        return ['value' => ['type' => 'string', 'enum' => Unit::values(), 'description' => self::description()]];
    }

    public function valid(array $data): bool
    {
        $value = $data['value'] ?? null;

        return is_string($value) && Unit::tryFrom($value) !== null;
    }

    /** TODO(#107): eval musí ověřit otázku místo tichého výběru u jednotky, kterou nejde přepočítat (kýbl, „běžný metr“), a přepočet se zápisem výsledku u té, kterou jde (cm na řádku v metrech). */
    private static function description(): string
    {
        $names = array_map(fn (Unit $unit) => $unit->value.' = '.$unit->label(), Unit::cases());

        return 'Jednotky: '.implode(', ', $names).'. Pokud řečená jednotka není v seznamu a nejde běžně přepočítat, zeptej se v questions, kterou z nabízených řemeslník myslí.';
    }
}
