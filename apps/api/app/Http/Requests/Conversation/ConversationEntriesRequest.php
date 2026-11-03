<?php

namespace App\Http\Requests\Conversation;

use Illuminate\Foundation\Http\FormRequest;

/** Dočtení rozhovoru po kurzoru: záznamy po `after_seq` (0 = od začátku), nejvýš `limit`. */
final class ConversationEntriesRequest extends FormRequest
{
    public const int MAX_LIMIT = 100;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'after_seq' => ['required', 'integer', 'min:0'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_LIMIT],
        ];
    }

    public function afterSeq(): int
    {
        return $this->integer('after_seq');
    }

    public function limit(): int
    {
        return $this->integer('limit', self::MAX_LIMIT);
    }
}
