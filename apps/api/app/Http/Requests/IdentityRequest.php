<?php

namespace App\Http\Requests;

use App\Domain\Users\SignIn\SignInOrigin;
use Illuminate\Foundation\Http\FormRequest;

final class IdentityRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return CredentialsRules::for($this);
    }

    /** Doplnění identity zařízení nenese: zámky platí pro číslo a adresu. */
    public function origin(): SignInOrigin
    {
        return new SignInOrigin($this->ip());
    }

    /** @return array<string, mixed> */
    public function credentials(): array
    {
        return CredentialsRules::credentials($this);
    }
}
