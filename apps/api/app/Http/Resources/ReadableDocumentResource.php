<?php

namespace App\Http\Resources;

use App\Domain\Users\LegalDocuments\ReadableDocument;
use App\Http\OpenApi\Names\Registries\ReadableDocumentName;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Dokument k přečtení (#178): znění s verzí a otiskem jako každý dokument
 * ({@see LegalDocumentResource}) a navíc text odkazu, který ho v aplikaci otevře. Jméno je
 * v kontraktu výčtem dokumentů k přečtení, stejně jako v požadavku přihlášení (#336).
 *
 * Moje rozhodnutí (implementace): skládá pole z {@see LegalDocumentResource}, nedědí z něj.
 * Scramble u kolekce potomka potomka `JsonResource` ukáže v kontraktu schéma rodiče.
 */
final class ReadableDocumentResource extends JsonResource
{
    /** Bez obalu `data`, stejně jako ostatní odpovědi API. */
    public static $wrap = null;

    public function __construct(private readonly ReadableDocument $document)
    {
        parent::__construct($document);
    }

    /**
     * `name` je v kontraktu výčet {@see ReadableDocumentName} z inline `@var` níž, PHPStan v něm vidí `string`.
     *
     * @return array{name: string, version: string, language: string, hash: string, content: string, title: string}
     */
    public function toArray(Request $request): array
    {
        return [
            ...(new LegalDocumentResource($this->document))->toArray($request),
            /**
             * Jméno dokumentu; jde do `documents[].name` a `opened_documents[].name` při registraci.
             *
             * @var ReadableDocumentName
             */
            'name' => $this->document->name(),
            /** Text odkazu nebo tlačítka, které dokument otevře; prostý text, ne Markdown. */
            'title' => $this->document->title(),
        ];
    }
}
