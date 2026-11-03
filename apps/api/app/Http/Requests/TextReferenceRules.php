<?php

namespace App\Http\Requests;

use App\Domain\Users\LegalDocuments\LegalText;
use Illuminate\Validation\Rule;

/**
 * Pravidla odkazu na znění právního dokumentu, které klient ukázal: jméno dokumentu, verze a otisk
 * ({@see LegalText::HASH_PATTERN}), jak je dostal z `GET /legal-documents`. Validace hlídá jen
 * tvar; zda znění sedí s vydaným, rozhoduje doména. Jedno místo pro registraci (souhlasy,
 * dokumenty k přečtení) i pro otevření dokumentu přihlášeným uživatelem (#342).
 */
final class TextReferenceRules
{
    /** Otisk znění: SHA-256, hex malými písmeny. */
    public const string HASH = 'regex:/^'.LegalText::HASH_PATTERN.'$/';

    /**
     * @param  string  $prefix  klíč, pod kterým odkaz v požadavku je (`consents.*.`; prázdný = kořen)
     * @param  list<string>  $names  přípustná jména dokumentů
     * @param  bool  $distinct  v seznamu každý dokument jednou
     * @return array<string, list<mixed>>
     */
    public static function of(string $prefix, array $names, bool $distinct = false): array
    {
        return [
            "{$prefix}name" => ['required', 'string', ...($distinct ? ['distinct'] : []), Rule::in($names)],
            "{$prefix}version" => ['required', 'string', 'max:32'],
            "{$prefix}hash" => ['required', 'string', self::HASH],
        ];
    }
}
