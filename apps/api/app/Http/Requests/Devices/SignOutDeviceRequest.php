<?php

namespace App\Http\Requests\Devices;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Odhlášení jiného zařízení (#515): vznik zařízení ze seznamu a podpis zařízení, ze kterého uživatel
 * odhlašuje. Bez podpisu požadavek projde validací a akce ho odmítne s důvodem (`rejected_signature`).
 */
final class SignOutDeviceRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** `signed_in_at` zařízení přesně tak, jak ho vrátil seznam zařízení. */
            'signed_in_at' => ['required', 'string', 'max:64'],
            /** Podpis zprávy klíčem tohoto zařízení (ECDSA P-256 se SHA-256, DER v base64). */
            'signature' => ['sometimes', 'nullable', 'string', 'max:256'],
        ];
    }

    public function signature(): ?string
    {
        $signature = $this->input('signature');

        return is_string($signature) ? $signature : null;
    }
}
