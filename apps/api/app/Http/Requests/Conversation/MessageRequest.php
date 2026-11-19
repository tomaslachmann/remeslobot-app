<?php

namespace App\Http\Requests\Conversation;

use App\Domain\Actions\PayloadFields;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Zpráva řemeslníka parťákovi: text, jak ho napsal nebo nadiktoval. Z místnosti zákazníka
 * (diktát „Diktuju“, #1212) nese i `room_id`: místnost, o jejíhož zákazníka jde, i když nemá jméno.
 */
final class MessageRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'text' => ['required', 'string', 'max:'.PayloadFields::MESSAGE_MAX_LENGTH],
            'room_id' => ['sometimes', 'nullable', 'uuid'],
        ];
    }

    /** Místnost, ze které řemeslník diktuje; `null` = obyčejná zpráva v rozhovoru. */
    public function roomId(): ?string
    {
        return $this->filled('room_id') ? strtolower($this->string('room_id')->value()) : null;
    }
}
