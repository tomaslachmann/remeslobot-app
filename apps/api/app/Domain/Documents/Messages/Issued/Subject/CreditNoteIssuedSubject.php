<?php

namespace App\Domain\Documents\Messages\Issued\Subject;

use App\Domain\Documents\Messages\Issued\CreditNoteIssuedTemplate;

/** Předmět e-mailu s vystaveným dobropisem (#2007): `„Dobropis 2026000016 – Koupelna Nováková“`. */
final readonly class CreditNoteIssuedSubject extends IssuedDocumentSubject
{
    public function name(): string
    {
        return CreditNoteIssuedTemplate::NAME;
    }

    protected function word(): string
    {
        return 'Dobropis';
    }
}
