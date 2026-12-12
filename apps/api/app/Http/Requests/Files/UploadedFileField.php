<?php

namespace App\Http\Requests\Files;

use App\Http\Responses\PostTooLarge;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\UploadedFile;
use LogicException;

/**
 * Nahraný soubor v poli `file` požadavku `multipart/form-data` (soubor do rozhovoru #504, podpis protokolu #1951).
 * Typ a velikost hlídá modul souborů podle obsahu, ne podle přípony. Patří jen do `FormRequest`.
 */
trait UploadedFileField
{
    /**
     * Soubor, který PHP kvůli velikosti zahodilo (nad `upload_max_filesize`, Dockerfile), je pro klienta
     * totéž jako celý požadavek nad `post_max_size`: 413 `file_too_large` ({@see PostTooLarge}),
     * ne chyba validace pole `file`.
     *
     * @throws PostTooLargeException
     */
    protected function prepareForValidation(): void
    {
        $file = $this->file('file');
        if ($file instanceof UploadedFile && in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw new PostTooLargeException;
        }
    }

    /** @return resource obsah nahraného souboru; volající ho zavře */
    public function contents(): mixed
    {
        $file = $this->file('file');
        $stream = $file instanceof UploadedFile ? fopen($file->getRealPath(), 'rb') : false;

        return $stream !== false ? $stream : throw new LogicException('Nahraný soubor nelze otevřít.');
    }
}
