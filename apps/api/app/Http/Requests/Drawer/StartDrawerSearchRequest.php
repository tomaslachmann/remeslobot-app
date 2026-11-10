<?php

namespace App\Http\Requests\Drawer;

use App\Domain\Actions\PayloadFields;
use App\Domain\Drawer\Sections\Sections;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Otázka řemeslníka z lišty v Šuplíku (#848): text, jak ho napsal nebo nadiktoval, a přihrádka,
 * ve které u toho je. Přihrádku zná jen registr přihrádek; bez ní se ptá z celého šuplíku.
 */
final class StartDrawerSearchRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'question' => ['required', 'string', 'max:'.PayloadFields::MESSAGE_MAX_LENGTH],
            'section' => ['sometimes', 'nullable', 'string', Rule::in(app(Sections::class)->names())],
        ];
    }

    public function question(): string
    {
        return $this->string('question')->value();
    }

    public function section(): ?string
    {
        return $this->filled('section') ? $this->string('section')->value() : null;
    }
}
