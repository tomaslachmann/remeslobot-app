<?php

namespace App\Http\Resources;

use App\Domain\Users\LegalDocuments\LegalDocument;
use App\Domain\Users\LegalDocuments\LegalText;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Právní dokument v aktuálním znění (#179). Otisk je SHA-256 nad UTF-8 bajty obsahu, takže
 * si ho klient může ověřit sám.
 *
 * Moje rozhodnutí (implementace): obsah jde přímo v odpovědi (Markdown), ne jako odkaz;
 * dokumenty mají dohromady jednotky kB a klient tak dostane přesně to znění, jehož otisk
 * posílá zpět. Není `final`: texty obrazovky registrace ({@see RegistrationTextsResource})
 * k týmž polím přidávají sekce.
 *
 * @property LegalText $resource
 */
class LegalDocumentResource extends JsonResource
{
    /** Bez obalu `data`, stejně jako ostatní odpovědi API. */
    public static $wrap = null;

    public function __construct(private readonly LegalDocument $document)
    {
        parent::__construct($document->current());
    }

    /** @return array{name: string, version: string, language: string, hash: string, content: string} */
    public function toArray(Request $request): array
    {
        return [
            /** Jméno dokumentu; u souhlasu jde do `consents[].name` při registraci. */
            'name' => $this->document->name(),
            /** Verze znění, například `2026-11-03.1`; posílá se zpět při registraci. */
            'version' => $this->resource->version,
            /** Jazyk znění (`cs`). */
            'language' => $this->resource->language,
            /** Otisk znění: SHA-256 nad UTF-8 bajty `content`, hex malými písmeny; posílá se zpět při registraci. */
            'hash' => $this->resource->hash(),
            /** Znění v Markdownu. */
            'content' => $this->resource->content(),
        ];
    }
}
