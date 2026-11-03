<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class IdentityRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return CredentialsRules::for($this);
    }

    /** @return array<string, mixed> */
    public function credentials(): array
    {
        return CredentialsRules::credentials($this);
    }
}
