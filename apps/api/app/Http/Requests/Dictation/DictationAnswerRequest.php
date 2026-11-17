<?php

namespace App\Http\Requests\Dictation;

use App\Http\OpenApi\Json\JsonObject;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Odpověď řemeslníka na otázku po domluvení. Otázku určí `slots` a `correction` přesně tak, jak je
 * vrátil stav diktátu v `questions`. Odpověď na otázku slotu je `slot` (jediný slot otázky)
 * a `value`: jedna z `options`, nebo u otázky bez možností hodnota druhu, který slot bere. Odpověď
 * na otázku opravy je `slot`, který se má podle opravy změnit (jeden ze `slots`), nebo `null` =
 * nic neměnit; `value` je `null`, hodnotu navrhla oprava.
 */
final class DictationAnswerRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'slots' => ['required', 'array', 'min:1', 'max:20'],
            'slots.*' => ['required', 'string', 'max:128'],
            /**
             * Úsek opravy otázky; `null` u otázky slotu.
             *
             * @var array{segment_id: string, from: int, to: int}|null
             */
            'correction' => ['present', 'nullable', 'array:segment_id,from,to', 'required_array_keys:segment_id,from,to'],
            'correction.segment_id' => ['required_with:correction', 'string', 'max:128'],
            'correction.from' => ['required_with:correction', 'integer', 'min:0', 'max:2147483647'],
            'correction.to' => ['required_with:correction', 'integer', 'min:0', 'max:2147483647'],
            'slot' => ['present', 'nullable', 'string', 'max:128'],
            /**
             * Hodnota slotu v tvaru hodnoty ze stavu diktátu, třeba `{"kind": "number", "value": 2}`.
             *
             * @var JsonObject|null
             */
            'value' => ['present', 'nullable', 'array'],
        ];
    }

    /** @return list<string> */
    public function slots(): array
    {
        /** @var list<string> */
        return $this->validated('slots');
    }

    /** @return array{segment_id: string, from: int, to: int}|null */
    public function correction(): ?array
    {
        /** @var array{segment_id: string, from: int|string, to: int|string}|null $correction */
        $correction = $this->validated('correction');

        return $correction === null ? null : ['segment_id' => $correction['segment_id'], 'from' => (int) $correction['from'], 'to' => (int) $correction['to']];
    }

    public function slot(): ?string
    {
        $slot = $this->validated('slot');

        return is_string($slot) ? $slot : null;
    }

    /** @return array<string, mixed>|null */
    public function value(): ?array
    {
        /** @var array<string, mixed>|null */
        return $this->validated('value');
    }
}
