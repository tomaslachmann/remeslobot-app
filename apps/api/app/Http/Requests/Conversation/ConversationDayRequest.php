<?php

namespace App\Http\Requests\Conversation;

use App\Support\Time\LocalDate;
use Illuminate\Foundation\Http\FormRequest;

/** Den rozhovoru: `date` (Y-m-d), bez něj dnešek firmy. */
final class ConversationDayRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'date' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:2000-01-01'],
        ];
    }

    public function day(): ?LocalDate
    {
        return $this->filled('date') ? LocalDate::fromString($this->string('date')->value()) : null;
    }
}
