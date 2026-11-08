<?php

namespace App\Http\Requests\Conversation;

use App\Domain\Actions\PayloadFields;
use Illuminate\Foundation\Http\FormRequest;

/** Zpráva řemeslníka parťákovi: text, jak ho napsal nebo nadiktoval. */
final class MessageRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'text' => ['required', 'string', 'max:'.PayloadFields::MESSAGE_MAX_LENGTH],
        ];
    }
}
