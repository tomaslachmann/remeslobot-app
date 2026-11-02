<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class IdentityRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return CredentialsRules::RULES;
    }

    /** @return array<string, mixed> */
    public function credentials(): array
    {
        /** @var array<string, mixed> */
        return $this->only(array_keys(CredentialsRules::RULES));
    }
}
