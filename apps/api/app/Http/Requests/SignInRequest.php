<?php

namespace App\Http\Requests;

use App\Domain\Users\Consents\Consents;
use App\Domain\Users\DeviceInfo;
use App\Domain\Users\Platform;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Přihlášení libovolným způsobem: údaje způsobu (`phone` a `code`, nebo `id_token`), zařízení
 * a souhlasy (povinné jen pro registraci nového uživatele). Které údaje způsob potřebuje,
 * ověří jeho modul (`invalid_credentials`).
 */
final class SignInRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...CredentialsRules::RULES,
            // Jméno posílá Apple jen při prvním přihlášení.
            'name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'device' => ['required', 'array'],
            'device.id' => ['required', 'uuid'],
            'device.platform' => ['required', Rule::enum(Platform::class)],
            'consents' => ['sometimes', 'array'],
            'consents.*' => ['string', Rule::in(app(Consents::class)->names())],
        ];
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
        /** @var array<string, mixed> */
        return $this->only(array_keys(CredentialsRules::RULES));
    }
}
