<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class PhoneRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['phone' => ['required', 'string', 'max:32']];
    }
}
