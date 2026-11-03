<?php

namespace App\Http\Resources;

use App\Domain\Users\Consents\Consent;
use App\Http\OpenApi\Names\Registries\ConsentName;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Povinný souhlas (#179, #336): znění s verzí a otiskem jako každý dokument
 * ({@see LegalDocumentResource}), jméno je v kontraktu výčtem z registru souhlasů, stejně jako
 * v požadavku přihlášení.
 *
 * Skládá pole z {@see LegalDocumentResource}, nedědí z něj: Scramble u kolekce potomka potomka
 * `JsonResource` ukáže v kontraktu schéma rodiče (jako {@see ReadableDocumentResource}).
 */
final class ConsentResource extends JsonResource
{
    /** Bez obalu `data`, stejně jako ostatní odpovědi API. */
    public static $wrap = null;

    public function __construct(private readonly Consent $consent)
    {
        parent::__construct($consent);
    }

    /**
     * `name` je v kontraktu výčet {@see ConsentName} z inline `@var` níž, PHPStan v něm vidí `string`.
     *
     * @return array{name: string, version: string, language: string, hash: string, content: string}
     */
    public function toArray(Request $request): array
    {
        return [
            ...(new LegalDocumentResource($this->consent))->toArray($request),
            /**
             * Jméno souhlasu; jde do `consents[].name` při registraci.
             *
             * @var ConsentName
             */
            'name' => $this->consent->name(),
        ];
    }
}
