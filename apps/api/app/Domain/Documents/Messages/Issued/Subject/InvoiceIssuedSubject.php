<?php

namespace App\Domain\Documents\Messages\Issued\Subject;

use App\Domain\Documents\Messages\Issued\InvoiceIssuedTemplate;

/** Předmět e-mailu s vystavenou fakturou (#2007): `„Faktura 2026000015 – Koupelna Nováková“`. */
final readonly class InvoiceIssuedSubject extends IssuedDocumentSubject
{
    public function name(): string
    {
        return InvoiceIssuedTemplate::NAME;
    }

    protected function word(): string
    {
        return 'Faktura';
    }
}
