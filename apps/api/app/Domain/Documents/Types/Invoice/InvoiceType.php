<?php

namespace App\Domain\Documents\Types\Invoice;

use App\Domain\Documents\Types\DocumentType;

/** Faktura (CONTEXT: Faktura): daňový doklad za provedenou práci, žádný jiný doklad neopravuje. */
final readonly class InvoiceType implements DocumentType
{
    public const string NAME = 'invoice';

    public function name(): string
    {
        return self::NAME;
    }

    public function corrects(): ?string
    {
        return null;
    }
}
