<?php

namespace App\Http\Requests\Me;

use App\Domain\People\Names\NameCase;
use App\Domain\People\Names\NameForms;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Oprava pádů jména účtu v Nastavení (#1060): totéž, co vrací `GET /me/name-forms` bez `name`
 * (`short_name`, `initial`, `name_forms` se čtyřmi pády), takže načtené tvary jdou poslat zpět.
 * Tvar hlídá jen délku; úplnost a řídicí znaky posoudí akce ({@see NameForms::fromModel()}).
 */
final class NameFormsRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rule = ['required', 'string', 'max:'.NameForms::MAX_LENGTH];
        $rules = ['short_name' => $rule, 'initial' => $rule, 'name_forms' => ['required', 'array']];
        foreach (NameCase::values() as $case) {
            $rules["name_forms.{$case}"] = $rule;
        }

        return $rules;
    }

    /**
     * Tvary ve tvaru {@see NameForms::toArray()}, který čeká akce.
     *
     * @return array<array-key, mixed>
     */
    public function forms(): array
    {
        $cases = $this->input('name_forms');

        return [...$this->only(['short_name', 'initial']), ...(is_array($cases) ? $cases : [])];
    }
}
