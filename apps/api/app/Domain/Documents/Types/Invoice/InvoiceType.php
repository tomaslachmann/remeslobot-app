<?php

namespace App\Domain\Documents\Types\Invoice;

use App\Domain\Documents\Types\DocumentType;
use LogicException;

/** Faktura (CONTEXT: Faktura): daňový doklad za provedenou práci, žádný jiný doklad neopravuje. */
final readonly class InvoiceType implements DocumentType
{
    public const string NAME = 'invoice';

    /** Nejvyšší pořadí v roce: rok a pořadí dají 10 číslic jako variabilní symbol. */
    public const int MAX_NUMBER = 999999;

    public function name(): string
    {
        return self::NAME;
    }

    public function corrects(): ?string
    {
        return null;
    }

    /** Rok a pořadí doplněné nulami na 10 číslic (`2026000015`), stejné jako VS. */
    public function documentNumber(int $year, int $number): string
    {
        if ($year < 1000 || $year > 9999 || $number < 1 || $number > self::MAX_NUMBER) {
            throw new LogicException("Číslo {$number} roku {$year} se do čísla dokladu nevejde.");
        }

        return sprintf('%04d%06d', $year, $number);
    }

    /** 1: faktura, daňový doklad. */
    public function isdocCode(): int
    {
        return 1;
    }
}
