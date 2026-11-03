<?php

namespace App\Http\Requests\Me;

use App\Domain\Users\Consents\RegistrationDocuments;
use App\Domain\Users\LegalDocuments\TextReference;
use App\Http\Requests\TextReferenceRules;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Dokument k přečtení, který si přihlášený uživatel otevřel (#342): jméno ze skupiny `documents`
 * v `GET /legal-documents`, verze a otisk znění, které aplikace ukázala, ve stejném tvaru jako
 * `opened_documents` při registraci.
 */
final class DocumentViewRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return TextReferenceRules::of('', app(RegistrationDocuments::class)->otherNames());
    }

    public function reference(): TextReference
    {
        return new TextReference($this->string('version')->value(), $this->string('hash')->value());
    }
}
