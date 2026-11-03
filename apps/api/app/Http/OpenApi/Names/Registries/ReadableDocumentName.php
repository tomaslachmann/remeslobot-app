<?php

namespace App\Http\OpenApi\Names\Registries;

use App\Domain\Users\Consents\RegistrationDocuments;
use App\Http\OpenApi\Names\RegistryNames;

/**
 * Jméno dokumentu k přečtení ({@see RegistrationDocuments::otherNames()}; `documents[].name`
 * a `opened_documents[].name` při registraci).
 */
final class ReadableDocumentName implements RegistryNames
{
    public static function names(): array
    {
        return app(RegistrationDocuments::class)->otherNames();
    }
}
