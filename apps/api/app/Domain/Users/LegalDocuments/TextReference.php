<?php

namespace App\Domain\Users\LegalDocuments;

/**
 * Znění, které klient uživateli ukázal: verze a otisk, jak je dostal z endpointu dokumentů
 * (`GET /legal-documents`, #179). Server ho porovná s aktuálním zněním ({@see LegalText::matches()}) a uloží až
 * vlastní hodnoty (#177).
 */
final readonly class TextReference
{
    /**
     * @param  string  $version  verze znění („2026-11-03.1“)
     * @param  string  $hash  otisk SHA-256 znění, hex malými písmeny ({@see LegalText::HASH_PATTERN})
     */
    public function __construct(
        public string $version,
        public string $hash,
    ) {}
}
