<?php

namespace App\Http\Requests\Drawer;

use App\Domain\Drawer\Records\RecordKind;
use App\Domain\Drawer\Records\RecordKinds;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Výpis záznamů šuplíku (#912): druh, jeho filtry a kurzor další stránky. Tady se ověří jen to, že filtry jsou mapa:
 * jestli druh existuje, jestli k němu pole patří a jakou smí mít hodnotu, ví jen registr druhů
 * a odmítne to sám jedním tvarem (`invalid_record_filter`), dřív než cokoli načte.
 *
 * Pravidla `filters.{pole}` jsou jen pro kontrakt (generátor z nich skládá parametry dotazu):
 * pole bere z registru (sjednocení polí všech druhů), takže se nový druh nebo filtr do kontraktu
 * dostane registrací, a žádné z nich nic neodmítá.
 */
final class DrawerRecordsRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(RecordKinds $kinds): array
    {
        $fields = array_values(array_unique(array_merge(...array_map(fn (RecordKind $kind) => $kind->filters()->fields(), $kinds->all()))));

        return [
            'kind' => ['required', 'string', 'max:64'],
            'filters' => ['sometimes', 'array'],
            ...array_fill_keys(array_map(fn (string $field) => "filters.{$field}", $fields), ['sometimes']),
            'cursor' => ['sometimes', 'string', 'max:512'],
        ];
    }

    public function kind(): string
    {
        return $this->string('kind')->value();
    }

    /**
     * Filtry tak, jak přišly; ověří je registr.
     *
     * @return array<string, mixed>
     */
    public function filters(): array
    {
        $filters = [];
        foreach ($this->array('filters') as $field => $value) {
            $filters[(string) $field] = $value;
        }

        return $filters;
    }

    public function cursor(): ?string
    {
        return $this->filled('cursor') ? $this->string('cursor')->value() : null;
    }
}
