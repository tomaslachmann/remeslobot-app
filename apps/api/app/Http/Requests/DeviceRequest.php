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
        ];
    }
}
