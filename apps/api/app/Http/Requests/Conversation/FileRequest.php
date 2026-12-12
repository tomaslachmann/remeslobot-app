<?php

namespace App\Http\Requests\Conversation;

use App\Domain\Actions\PayloadFields;
use App\Http\Requests\Files\UploadedFileField;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Soubor řemeslníka parťákovi (#504), třeba fotka účtenky: `file` jako `multipart/form-data`, k tomu
 * volitelně věta `text`. Jen obrázek do 20 MB; typ a velikost hlídá modul souborů podle obsahu, ne podle přípony.
 */
final class FileRequest extends FormRequest
{
    use UploadedFileField;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file'],
            'text' => ['sometimes', 'string', 'max:'.PayloadFields::MESSAGE_MAX_LENGTH],
        ];
    }

    /** Věta, kterou řemeslník soubor doprovodil; `null` = jen soubor. */
    public function caption(): ?string
    {
        return $this->filled('text') ? $this->string('text')->value() : null;
    }
}
