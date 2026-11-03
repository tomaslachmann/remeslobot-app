<?php

namespace App\Http\Requests\Company;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Hledání v registru: buď `ico`, nebo `name`. Co z věty řemeslníka je IČO a co jméno, rozhodne
 * volající (model nebo obrazovka), server text nerozkládá (ADR 0041).
 */
final class BusinessRegisterSearchRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // Tvar a kontrolní číslici ověří doména (odmítnutí `invalid_ico`).
            'ico' => ['required_without:name', 'prohibits:name', 'string', 'max:32'],
            // Obchodní jméno, jak ho řemeslník řekl; ARES přijme nejvýš 2 000 znaků.
            'name' => ['required_without:ico', 'string', 'max:2000'],
        ];
    }
}
