<?php

namespace App\Http\Requests\Proposals;

use App\Domain\Units\Unit;
use App\Http\OpenApi\Names\Registries\VatCodeName;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Položky upravené přímo na kartě (#1490): všechny položky karty v pořadí, jak je karta ukazuje (`preview.lines`),
 * s hodnotami, které řemeslník přepsal. Tvar a meze hodnot (kladné množství, cena v mezích, sazba, kterou firma smí
 * použít) ověří úprava konceptu stejně jako u úpravy větou, ne tenhle požadavek.
 */
final class CardLinesRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** Verze konceptu z karty (`expected_version` ve vstupu karty). */
            'expected_version' => ['required', 'integer', 'min:1'],
            /** Všechny položky karty v pořadí karty; přidat nebo odebrat položku tu nejde. */
            'lines' => ['required', 'array', 'list', 'min:1'],
            /** Název položky. */
            'lines.*.name' => ['required', 'string'],
            /** Množství jako desetinné číslo v textu s tečkou, nejvýš tři desetinná místa. */
            'lines.*.quantity' => ['required', 'string'],
            /** Jednotka. */
            'lines.*.unit' => ['required', 'string', Rule::in(Unit::values())],
            /** Cena za jednotku v haléřích. */
            'lines.*.unit_price' => ['required', 'integer'],
            /**
             * Kód sazby DPH; neplátce `null`.
             *
             * @var VatCodeName|null
             */
            'lines.*.vat_code' => ['present', 'nullable', 'string'],
        ];
    }

    /** @return list<array{name: string, quantity: string, unit: string, unit_price: int, vat_code: string|null}> */
    public function lines(): array
    {
        // Pravidlo `integer` pustí i číslo v textu, proto cena přetypovaná.
        /** @var list<array{name: string, quantity: string, unit: string, unit_price: int|string, vat_code: string|null}> $lines */
        $lines = $this->validated('lines');

        return array_map(fn (array $line): array => [
            'name' => $line['name'],
            'quantity' => $line['quantity'],
            'unit' => $line['unit'],
            'unit_price' => (int) $line['unit_price'],
            'vat_code' => $line['vat_code'],
        ], $lines);
    }
}
