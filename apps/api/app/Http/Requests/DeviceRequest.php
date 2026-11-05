<?php

namespace App\Http\Requests;

use App\Domain\Users\Platform;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class DeviceRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'platform' => ['required', Rule::enum(Platform::class)],
            // APNs/FCM token; null = zařízení oznámení nechce.
            'push_token' => ['present', 'nullable', 'string', 'max:4096'],
            // Veřejný klíč P-256 pro podpis peněžních akcí: base64 SubjectPublicKeyInfo (DER). Bez pole se klíč nemění.
            'signing_public_key' => ['sometimes', 'string', 'max:1024'],
        ];
    }

    public function signingPublicKey(): ?string
    {
        $key = $this->input('signing_public_key');

        return is_string($key) ? $key : null;
    }
}
