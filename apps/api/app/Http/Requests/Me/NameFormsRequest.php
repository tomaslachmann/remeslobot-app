<?php

namespace App\Http\Requests\Me;

use App\Domain\People\Names\NameCase;
use App\Domain\People\Names\NameForms;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Oprava pádů jména účtu v Nastavení (#1060): všech šest hodnot, ve stejném tvaru, v jakém je vrací
 * `GET /me/name-forms`. Tvar hlídá jen délku; úplnost a řídicí znaky posoudí akce ({@see NameForms::fromModel()}).
 */
final class NameFormsRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rule = ['required', 'string', 'max:'.NameForms::MAX_LENGTH];
        $rules = ['short_name' => $rule, 'initial' => $rule];
        foreach (NameCase::values() as $case) {
            $rules[$case] = $rule;
        }

        return $rules;
    }

    /** @return array<array-key, mixed> */
    public function forms(): array
    {
        return $this->only(array_keys($this->rules()));
    }
}
