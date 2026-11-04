<?php

namespace App\Domain\BusinessRegister;

/**
 * Kód právní formy (číselník ARES PravniForma): tři číslice. Strukturovaný identifikátor,
 * ne přirozený jazyk (CLAUDE.md, ADR 0041). Tvar hlídá i CHECK `companies_legal_form_check`;
 * hodnota z ovladače registru se k němu dostane jen přes {@see parse()}, takže neplatný kód
 * skončí odmítnutím, ne chybou databáze.
 */
final readonly class LegalForm
{
    private function __construct(public string $value) {}

    /** @throws InvalidLegalForm hodnota nemá tři číslice */
    public static function parse(string $value): self
    {
        if (preg_match('/^[0-9]{3}$/D', $value) !== 1) {
            throw InvalidLegalForm::create();
        }

        return new self($value);
    }
}
