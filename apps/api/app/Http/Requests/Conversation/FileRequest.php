<?php

namespace App\Http\Requests\Conversation;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Http\Responses\PostTooLarge;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use LogicException;

/**
 * Soubor řemeslníka parťákovi (#504), třeba fotka účtenky: `file` jako `multipart/form-data`, k tomu
 * volitelně věta `text`. Jen obrázek do 20 MB; typ a velikost hlídá modul souborů podle obsahu, ne podle přípony.
 */
final class FileRequest extends FormRequest
{
    /**
     * Soubor, který PHP kvůli velikosti zahodilo (nad `upload_max_filesize`, Dockerfile), je odmítnutí
     * `file_too_large` jako soubor nad limitem obsahu, ne chyba validace pole `file`. Celý požadavek
     * nad `post_max_size` odmítne už framework (413, {@see PostTooLarge}).
     *
     * @throws Rejection
     */
    protected function prepareForValidation(): void
    {
        $file = $this->file('file');
        if ($file instanceof UploadedFile && in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw PostTooLarge::rejection();
        }
    }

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
