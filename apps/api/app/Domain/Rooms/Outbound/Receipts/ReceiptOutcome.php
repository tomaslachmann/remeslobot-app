<?php

namespace App\Domain\Rooms\Outbound\Receipts;

/** Jak dopadla doručenka v {@see DeliveryReceipts::record()}. */
enum ReceiptOutcome
{
    /** Patří k odeslanému pokusu zprávy firmy; stav se zapsal, nebo už byl dál (opakovaná, opožděná). */
    case Matched;

    /** Neznámá nebo cizí reference, pokus, který zpráva nemá: nic se nezměnilo. */
    case Unmatched;

    /** Pokus ještě nemá výsledek odeslání: poskytovatel má doručenku zopakovat. */
    case Retry;
}
