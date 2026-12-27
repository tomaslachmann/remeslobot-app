<?php

namespace App\Domain\Proposals;

/**
 * Čekající otázky po vrácené změně faktury („Na faktuře … zase zbývá zaplatit …, ale připomínku zákazník nedostal. Mám mu
 * ji poslat?“, ADR 0050), jak je smí číst zbytek aplikace. Dokud taková otázka čeká, další připomínka téže faktury
 * nevznikne (#2479; zakladatel 26. 12. 2026: „Ano, počkat (Doporučeno)“); jiných faktur téhož zákazníka se to netýká.
 * Počítá se jen otázka, po jejímž „ano“ by zpráva ještě odešla: po další platbě stará částka neplatí, otázka už nic
 * nepošle a připomínku zbytku by držela zbytečně. Čte ve firmě volajícího.
 */
interface ReturnedInvoiceQuestions
{
    /** Otázka na kteroukoli zprávu o faktuře `$documentId`, připomínku i odpověď s částkou: Bára sama další připomínku nezačne. */
    public function waitingOn(string $documentId): ?Proposal;

    /**
     * Otázka na připomínku faktury `$documentId`: když si o připomínku řekne řemeslník, je to právě tahle a druhá vedle ní
     * nevznikne. Otázka na odpověď s částkou jeho pokyn nenahrazuje.
     */
    public function waitingReminder(string $documentId): ?Proposal;
}
