<?php

namespace App\Domain\Users\LegalDocuments;

/**
 * Krátké texty obrazovky registrace rozložené podle strojových klíčů sekcí (#179): co
 * aplikace ukáže jako nadpis, vysvětlení, popisek každého políčka souhlasu, informaci pod
 * políčky a tlačítko. Rozklad dělá modul dokumentu ({@see RegistrationScreen::texts()}) podle
 * klíčů, které jeho formát definuje, ne podle znění nadpisů (ADR 0041).
 */
final readonly class RegistrationScreenTexts
{
    /**
     * @param  array<string, string>  $consentLabels  popisek políčka podle jména souhlasu
     */
    public function __construct(
        public string $title,
        public string $explanation,
        public array $consentLabels,
        public string $note,
        public string $submit,
    ) {}
}
