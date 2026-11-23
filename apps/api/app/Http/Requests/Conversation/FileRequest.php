<?php

namespace App\Http\Requests\Conversation;

use App\Domain\Actions\PayloadFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use LogicException;

/**
 * Soubor řemeslníka parťákovi (#504), třeba fotka účtenky: `file` jako `multipart/form-data`, k tomu
 * volitelně věta `text`. Povolené typy a velikosti hlídá modul souborů podle obsahu, ne podle přípony.
 */
final class FileRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file'],
            'text' => ['sometimes', 'string', 'max:'.PayloadFields::MESSAGE_MAX_LENGTH],
        ];
    }

    /** @return resource obsah nahraného souboru; volající ho zavře */
    public function contents(): mixed
    {
        $file = $this->file('file');
        $stream = $file instanceof UploadedFile ? fopen($file->getRealPath(), 'rb') : false;

        return $stream !== false ? $stream : throw new LogicException('Nahraný soubor nelze otevřít.');
    }

    /** Věta, kterou řemeslník soubor doprovodil; `null` = jen soubor. */
    public function caption(): ?string
    {
        return $this->filled('text') ? $this->string('text')->value() : null;
    }
}
