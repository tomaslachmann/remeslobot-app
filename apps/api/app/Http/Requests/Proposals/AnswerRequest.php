<?php

namespace App\Http\Requests\Proposals;

use App\Http\OpenApi\Json\JsonObject;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Odpověď řemeslníka na návrh: jedna z voleb, které návrh nabízí ve výpisu (`answer_options`),
 * nebo odpověď vlastními slovy v poli `free_text_field`. Co je platná odpověď, rozhodne druh
 * návrhu (`invalid_answer`).
 */
final class AnswerRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /**
             * Odpověď přesně v tvaru volby z výpisu, třeba `{"decision": "approve"}`.
             *
             * @var JsonObject
             */
            'answer' => ['required', 'array'],
        ];
    }

    /** @return array<string, mixed> */
    public function answer(): array
    {
        /** @var array<string, mixed> */
        return $this->input('answer');
    }
}
