<?php

namespace App\Http\Requests\Conversation;

use Illuminate\Foundation\Http\FormRequest;

/** Zpráva řemeslníka parťákovi: text, jak ho napsal nebo nadiktoval. */
final class MessageRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'text' => ['required', 'string', 'max:10000'],
        ];
    }
}
