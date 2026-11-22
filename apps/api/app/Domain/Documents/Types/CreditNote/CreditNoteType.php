<?php

namespace App\Domain\Documents\Types\CreditNote;

use App\Domain\Documents\Types\DocumentType;
use App\Domain\Documents\Types\Invoice\InvoiceType;

/**
 * Dobropis (CONTEXT: Dobropis): jediný způsob, jak opravit vystavenou fakturu. Má vlastní číselnou
 * řadu a odkazuje na fakturu, kterou opravuje. Částky a den plnění původní faktury řeší #54.
 */
final readonly class CreditNoteType implements DocumentType
{
    public const string NAME = 'credit_note';

    public function name(): string
    {
        return self::NAME;
    }

    public function corrects(): ?string
    {
        return InvoiceType::NAME;
    }
}
