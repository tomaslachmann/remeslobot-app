<?php

namespace App\Domain\Proposals\Commands\SettleInvoiceReminder;

use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ReturnedInvoiceQuestions;

/**
 * Port: připomínka platby faktury složená pro kartu, kterou po „Nezaplatil, připomeň“ založí kód (#1522). Implementuje ho
 * modul Assistant (katalog šablon a ověření tvrzení jsou jeho), ať Proposals nezávisí na tazích.
 */
interface InvoiceReminderDrafts
{
    /**
     * Věta karty, text zprávy, šablona a ID záznamů připomínky faktury `$documentId` zákazníkovi z místnosti `$roomId`.
     *
     * @return array{question: string, text: string, template: string, ids: array<string, string>}
     *
     * @throws Rejection když zpráva teď vzniknout nemůže nebo by ji odeslání po schválení zastavilo; důvod pro řemeslníka
     */
    public function draft(string $companyId, string $roomId, string $documentId): array;

    /**
     * Čekající karta s připomínkou faktury `$documentId`, jejíž text z ní pořád platí, nebo otázka po stornu platby, jestli
     * zastavenou připomínku poslat ({@see ReturnedInvoiceQuestions::waitingReminder()}); jinak `null`. Druhá vedle ní nevznikne.
     */
    public function waiting(string $companyId, string $documentId): ?Proposal;
}
