<?php

namespace App\Http\Resources;

use App\Domain\Users\LegalDocuments\LegalText;
use App\Domain\Users\LegalDocuments\RegistrationScreen;
use App\Domain\Users\LegalDocuments\RegistrationScreenTexts;
use Illuminate\Http\Request;

/**
 * Texty obrazovky registrace (#179): celé znění s verzí a otiskem jako každý dokument a navíc
 * sekce obrazovky podle strojových klíčů, které aplikace ukáže. Otisk je dál nad celým
 * zněním (`content`), sekce jsou jen jeho rozklad.
 *
 * @property LegalText $resource
 */
final class RegistrationTextsResource extends LegalDocumentResource
{
    public function __construct(RegistrationScreen $document, private readonly RegistrationScreenTexts $sections)
    {
        parent::__construct($document);
    }

    /** @return array{name: string, version: string, language: string, hash: string, content: string, sections: RegistrationScreenTextsResource} */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            /** Sekce obrazovky rozložené podle strojových klíčů znění; každá sekce je prostý text, ne Markdown. */
            'sections' => new RegistrationScreenTextsResource($this->sections),
        ];
    }
}
