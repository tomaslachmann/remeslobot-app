<?php

namespace App\Http\Requests\HandoverProtocols;

use App\Domain\HandoverProtocols\Content\HandoverContent;
use App\Http\Requests\Files\UploadedFileField;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Podpis předávacího protokolu (#1951) jako `multipart/form-data`: obrázek podpisu prstem `file`, verze protokolu,
 * kterou zákazník viděl, `version` a volitelně výhrady zákazníka `reservations`.
 */
final class SignHandoverProtocolRequest extends FormRequest
{
    use UploadedFileField;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file'],
            'version' => ['required', 'integer', 'min:1'],
            'reservations' => ['sometimes', 'nullable', 'string', 'max:'.HandoverContent::MAX_TEXT],
        ];
    }

    /** Výhrady, jak je zákazník podepisuje (nahradí dosavadní); `null` = výhrady v protokolu beze změny. */
    public function reservations(): ?string
    {
        return $this->filled('reservations') ? $this->string('reservations')->value() : null;
    }
}
