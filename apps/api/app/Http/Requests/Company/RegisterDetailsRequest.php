<?php

namespace App\Http\Requests\Company;

use Illuminate\Foundation\Http\FormRequest;

/** Potvrzení subjektu z registru ťuknutím: IČO vybraného subjektu a verze firmy. */
final class RegisterDetailsRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'ico' => ['required', 'string', 'max:32'],
            'version' => ['required', 'integer', 'min:1'],
        ];
    }
}
