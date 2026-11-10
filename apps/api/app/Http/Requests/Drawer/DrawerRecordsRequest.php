<?php

namespace App\Http\Requests\Drawer;

use App\Domain\Drawer\Records\RecordKind;
use App\Domain\Drawer\Records\RecordKinds;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Výpis záznamů šuplíku (#912): druh, jeho filtry a kurzor další stránky. Pole filtrů bere
 * z registru druhů (sjednocení polí všech druhů), takže nový druh nebo filtr se do kontraktu
 * dostane registrací. Jestli druh existuje, jestli pole patří právě jemu a jakou smí mít hodnotu,
 * ví jen registr a odmítne to sám, dřív než cokoli načte.
 */
final class DrawerRecordsRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(RecordKinds $kinds): array
    {
        $fields = array_values(array_unique(array_merge(...array_map(fn (RecordKind $kind) => $kind->filters()->fields(), $kinds->all()))));

        return [
            'kind' => ['required', 'string', 'max:64'],
            'filters' => ['sometimes', 'array:'.implode(',', $fields)],
            ...array_fill_keys(array_map(fn (string $field) => "filters.{$field}", $fields), ['sometimes', 'string', 'max:64']),
            'cursor' => ['sometimes', 'string', 'max:512'],
        ];
    }

    public function kind(): string
    {
        return $this->string('kind')->value();
    }

    /** @return array<string, string> */
    public function filters(): array
    {
        $filters = [];
        foreach ($this->array('filters') as $field => $value) {
            if (is_string($value)) {
                $filters[(string) $field] = $value;
            }
        }

        return $filters;
    }

    public function cursor(): ?string
    {
        return $this->filled('cursor') ? $this->string('cursor')->value() : null;
    }
}
