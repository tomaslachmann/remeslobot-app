<?php

namespace App\Domain\BusinessRegister;

/**
 * DIČ (CONTEXT: DIČ): CZ a 8 až 10 číslic. Strukturovaný identifikátor, ne přirozený jazyk (CLAUDE.md,
 * ADR 0041): kontrola hlídá jen tvar, stejný pro údaje firmy i pro fakturační údaje člověka.
 */
final readonly class VatId
{
    /** Tvar DIČ; pravidlo `regex` požadavku na údaje firmy ho používá taky. */
    public const string PATTERN = '/^CZ[0-9]{8,10}$/';

    private function __construct(public string $value) {}

    /**
     * Mezery ve skupinách („CZ 123 45 678“) se vynechají, stejně jako u {@see Ico}.
     *
     * @throws InvalidVatId hodnota nemá tvar DIČ
     */
    public static function parse(string $value): self
    {
        $compact = (string) preg_replace('/\s+/u', '', $value);
        if (preg_match(self::PATTERN, $compact) !== 1) {
            throw InvalidVatId::create();
        }

        return new self($compact);
    }
}
