<?php

namespace App\Domain\Proposals;

/**
 * Čekající otázky po vrácené změně nabídky („Původní nabídku na … zákazník nedostal. Mám mu ji poslat?“, ADR 0050), jak je
 * smí číst zbytek aplikace. Dokud taková otázka čeká, Bára tutéž nabídku sama nepřipomene (#2522, stejně jako fakturu
 * {@see ReturnedInvoiceQuestions}); jiných nabídek téhož zákazníka se to netýká. Počítá se jen otázka, po jejímž „ano“ by
 * zpráva ještě odešla. Čte ve firmě volajícího.
 */
interface ReturnedQuoteQuestions
{
    /** Otázka na kteroukoli zprávu o nabídce `$quoteId`: „Posílám nabídku“ i odpověď s její cenou. */
    public function waitingOn(string $quoteId): ?Proposal;
}
