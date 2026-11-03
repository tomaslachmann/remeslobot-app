<?php

namespace App\Http\Requests;

use App\Domain\Users\Consents\Consents;
use App\Domain\Users\DeviceInfo;
use App\Domain\Users\Platform;
use App\Domain\Users\SignIn\SignInOrigin;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Přihlášení libovolným způsobem: údaje podle modulu způsobu ({@see CredentialsRules}),
 * zařízení a souhlasy (povinné jen pro registraci nového uživatele).
 */
final class SignInRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...CredentialsRules::for($this),
            // Jméno posílá Apple jen při prvním přihlášení.
            'name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'device' => ['required', 'array'],
            'device.id' => ['required', 'uuid'],
            'device.platform' => ['required', Rule::enum(Platform::class)],
            'consents' => ['sometimes', 'array'],
            'consents.*' => ['string', Rule::in(app(Consents::class)->names())],
        ];
    }

    public function origin(): SignInOrigin
    {
        return new SignInOrigin($this->ip(), $this->string('device.id')->value());
    }

    public function device(): DeviceInfo
    {
        return new DeviceInfo($this->string('device.id')->value(), $this->string('device.platform')->value());
    }

    /** @return list<string> */
    public function consents(): array
    {
        /** @var list<string> $consents */
        $consents = $this->array('consents');

        return array_values(array_unique($consents));
    }

    /** @return array<string, mixed> */
    public function credentials(): array
    {
        return CredentialsRules::credentials($this);
    }
}
