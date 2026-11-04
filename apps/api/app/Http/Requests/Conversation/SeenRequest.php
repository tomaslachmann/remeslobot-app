<?php

namespace App\Http\Requests\Conversation;

use Illuminate\Foundation\Http\FormRequest;

/** Kam řemeslník v rozhovoru dočetl: `seq` posledního záznamu, který viděl na obrazovce (ne otevření aplikace). */
final class SeenRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'seq' => ['required', 'integer', 'min:1'],
        ];
    }

    public function seq(): int
    {
        return $this->integer('seq');
    }
}
