<?php

namespace App\Domain\Crystallization\Values;

use App\Domain\Crystallization\Output\OutputFields;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Support\Registry\NamedRegistry;

/**
 * Registr druhů hodnot slotu podle `kind`. Skládá z modulů schéma hodnoty a čte hodnotu
 * z výstupu modelu, aniž by se podle druhu větvil.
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
        $properties = ['kind' => ['type' => 'string', 'enum' => [$name]], ...$this->get($name)->properties()];

        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => array_keys($properties),
            'additionalProperties' => false,
        ];
    }

    /**
     * Schéma hodnoty, která je jedním z druhů `$names` (jeden union parametr).
     *
     * @param  non-empty-list<string>  $names
     * @return array<string, mixed>
     */
    public function union(array $names): array
    {
        return ['anyOf' => array_map($this->schema(...), $names)];
    }

    /**
     * Hodnota slotu z objektu hodnoty ve výstupu modelu; `null` = smazat.
     *
     * @param  array<string, mixed>  $data
     */
    public function read(array $data): ?SlotValue
    {
        return $this->get(OutputFields::string($data, 'kind'))->value($data);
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
