<?php

namespace App\Http\Requests\Rooms;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Historie místnosti (#183): zprávy před zprávou `before_id` (bez ní nejnovější), nejvýš `limit`,
 * s `job_id` jen kapitola té zakázky.
 */
final class RoomMessagesRequest extends FormRequest
{
    public const int DEFAULT_LIMIT = 50;

    public const int MAX_LIMIT = 100;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'job_id' => ['sometimes', 'uuid'],
            'before_id' => ['sometimes', 'uuid'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_LIMIT],
        ];
    }

    public function jobId(): ?string
    {
        return $this->filled('job_id') ? strtolower($this->string('job_id')->value()) : null;
    }

    public function beforeId(): ?string
    {
        return $this->filled('before_id') ? strtolower($this->string('before_id')->value()) : null;
    }

    public function limit(): int
    {
        return $this->integer('limit', self::DEFAULT_LIMIT);
    }
}
