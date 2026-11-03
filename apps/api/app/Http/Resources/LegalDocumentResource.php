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
 * posílá zpět.
 *
 * @property LegalText $resource
 */
final class LegalDocumentResource extends JsonResource
{
    /** Bez obalu `data`, stejně jako ostatní odpovědi API. */
    public static $wrap = null;

    private readonly string $name;

    public function __construct(LegalDocument $document)
    {
        parent::__construct($document->current());
        $this->name = $document->name();
    }

    /** @return array{name: string, version: string, language: string, hash: string, content: string} */
    public function toArray(Request $request): array
    {
        return [
            /**
             * Jméno dokumentu; u souhlasu jde do `consents[].name` při registraci.
             *
             * @var string
             */
            'name' => $this->name,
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
