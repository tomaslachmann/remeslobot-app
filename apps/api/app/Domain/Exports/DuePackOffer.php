<?php

namespace App\Domain\Exports;

/** Port nabídky balíku pro účetní, na kterou přišel čas ({@see PackOffers}, #2442): osloví řemeslníka. */
interface DuePackOffer
{
    /** Volá se ve firmě balíku; opakované volání nic nezdvojí. */
    public function offer(string $exportId): void;
}
