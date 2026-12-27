<?php

namespace App\Domain\Exports;

/**
 * Port nabídky balíku pro účetní, na kterou přišel čas ({@see PackOffers}, #2442). Volá se ve firmě balíku; opakované
 * volání nic nezdvojí.
 */
interface DuePackOffer
{
    /** Je balík ještě co nabízet: neodešel, neměl kartu a nenahradil ho novější? */
    public function open(string $exportId): bool;

    /**
     * Nabídne balík řemeslníkovi kartou, nebo mu řekne, co k poslání chybí. Jestli ho nabídnout, posoudilo myšlení podle dohod.
     *
     * @return string|null ID karty nebo oznámení; `null`, když teď není co nabídnout nebo se balík sestavuje znovu
     */
    public function offer(string $exportId): ?string;
}
