<?php

namespace App\Domain\Crystallization\Values;

use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Crystallization\Output\OutputFields;
use App\Domain\Crystallization\References\Reference;
use App\Domain\Crystallization\Schemas\JsonShapes;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Support\Registry\NamedRegistry;

/**
 * Registr druhů hodnot slotu podle `kind`. Skládá z modulů schéma hodnoty, ověří a přečte
 * hodnotu z výstupu modelu, aniž by se podle druhu větvil.
 *
 * @extends NamedRegistry<ValueKind>
 */
final class ValueKinds extends NamedRegistry
{
    /**
     * Schéma jedné hodnoty druhu `$name`: objekt s `kind` a poli druhu, všechna povinná.
     *
     * @return array<string, mixed>
     */
    public function schema(string $name): array
    {
        return StrictSchema::object(['kind' => JsonShapes::oneOf([$name]), ...$this->get($name)->properties()]);
    }

    /**
     * Schéma hodnoty, která je jedním z druhů `$names` nebo z druhů, které smí do každého
     * slotu (jeden union parametr).
     *
     * @param  list<string>  $names
     * @return array<string, mixed>
     */
    public function union(array $names): array
    {
        return ['anyOf' => array_map($this->schema(...), array_values(array_unique([...$names, ...$this->everySlot()])))];
    }

    /**
     * Druhy hodnot, které smí do každého slotu (smazání).
     *
     * @return list<string>
     */
    public function everySlot(): array
    {
        return array_values(array_map(fn (ValueKind $kind) => $kind->name(), array_filter($this->all(), fn (ValueKind $kind) => $kind->fitsEverySlot())));
    }

    /** @param  array<string, mixed>  $data  objekt hodnoty, který prošel schématem */
    public function valid(array $data): bool
    {
        return $this->get(OutputFields::string($data, 'kind'))->valid($data);
    }

    /**
     * Hodnota slotu z platného objektu hodnoty ve výstupu modelu; `null` = smazat.
     *
     * @param  array<string, mixed>  $data
     */
    public function read(array $data): ?SlotValue
    {
        return $this->get(OutputFields::string($data, 'kind'))->value($data);
    }

    /** Odkaz na id z kontextu firmy, na který hodnota slotu odkazuje; `null` = neodkazuje. */
    public function reference(SlotValue $value): ?Reference
    {
        return $this->get(OutputFields::string($value->data, 'kind'))->reference($value->data);
    }

    /** Jak řemeslník řekl to, čím hodnota pojmenuje řádek bloku; `null` = řádek nepojmenuje. */
    public function rowName(SlotValue $value): ?string
    {
        return $this->get(OutputFields::string($value->data, 'kind'))->rowName($value->data);
    }

    protected function kind(): string
    {
        return 'Druh hodnoty slotu';
    }

    protected function type(): string
    {
        return ValueKind::class;
    }
}
