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
            // Tokeny živé aktivity iPhonu s další zastávkou (#495): běžící aktivity a pro spuštění ze serveru. Bez pole
            // se nemění, `null` = není. Neposílají se spolu s podpisovým klíčem.
            'live_activity_token' => ['sometimes', 'nullable', 'string', 'max:4096', 'missing_with:signing_public_key'],
            'live_activity_start_token' => ['sometimes', 'nullable', 'string', 'max:4096', 'missing_with:signing_public_key'],
        ];
    }

    /** @return array{live_activity_token?: string|null, live_activity_start_token?: string|null} jen poslaná pole */
    public function liveActivity(): array
    {
        $tokens = [];
        foreach (['live_activity_token', 'live_activity_start_token'] as $field) {
            if ($this->has($field)) {
                $token = $this->input($field);
                $tokens[$field] = is_string($token) ? $token : null;
            }
        }

        return $tokens;
    }

    public function signingPublicKey(): ?string
    {
        $key = $this->input('signing_public_key');

        return is_string($key) ? $key : null;
    }
}
