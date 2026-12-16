<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Documents;

use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Document;
use Carbon\CarbonImmutable;

/**
 * Přeplatek po dobropisu ve složce (#1524, story #1516, UC-7): faktura zaplacená a pak dobropisovaná, takže řemeslník
 * zákazníkovi dluží, kolik ukazuje záporný zbytek z {@see DocumentBilling::balances()}.
 * Zakladatel 25. 11. 2026: „Bára to jen řekne (Doporučeno)“: řekne řemeslníkovi, že zákazníkovi dluží, a zeptá se,
 * jestli peníze vrátil; nic se neeviduje. Vrácení tedy přeplatek nikdy neuzavře, a proto je ve složce jen tam a jen
 * tak dlouho, kde Bára zároveň vidí, že už to řekla (žádný nový stav ani tabulka):
 * - jen v okně složky ({@see Dossier::DAYS} dní) od posledního dobropisu k faktuře; ve stejném okně jsou její otázka
 *   a jeho odpověď (`waiting_for_tradesman`, `settled_cards`, `what_you_did`), po něm zmizí přeplatek i ony;
 * - jen ve složce subjektu, kde o dokladu myslí a ptá se: faktura se zakázkou ve složce zakázky (dobropis ji budí
 *   podnětem, #1518), faktura na kontakt bez zakázky ve složce firmy (porada; podnět dobropisu bez zakázky není).
 *   Složka člověka ani porada u faktury se zakázkou ho nenesou: karty nad zakázkou v nich nejsou vidět, ptala by se znovu.
 *
 * @phpstan-import-type Focus from DossierSubject
 */
final readonly class DocumentOverpayments
{
    /**
     * Kolik řemeslník dluží zákazníkovi u dokladů z `$issued`, které přeplatek ve složce `$focus` nesou, v haléřích
     * přesně podle zbytku (kladné číslo).
     *
     * @param  Focus  $focus
     * @param  list<Document>  $issued
     * @param  array<string, array{state: BillingState, outstanding: int}>  $balances
     * @return array<string, int> ID dokladu => dluh zákazníkovi v haléřích
     */
    public function of(array $focus, array $issued, array $balances, CarbonImmutable $now): array
    {
        $candidates = array_values(array_filter($issued, fn (Document $document) => self::overpaid($balances[$document->id])
            && ($focus['job_id'] !== null || (isset($focus['company_wide']) && $document->job_id === null))));
        if ($candidates === []) {
            return [];
        }
        $fresh = Document::query()
            ->whereIn('original_document_id', array_map(fn (Document $document) => $document->id, $candidates))
            ->where('state', Document::ISSUED)
            ->where('issued_at', '>=', $now->subDays(Dossier::DAYS)->utc()->format('Y-m-d H:i:s.uP'))
            ->distinct()->pluck('original_document_id')->map(fn (mixed $id): string => is_string($id) ? $id : '')->all();

        $owed = [];
        foreach ($candidates as $document) {
            if (in_array($document->id, $fresh, true)) {
                $owed[$document->id] = -$balances[$document->id]['outstanding'];
            }
        }

        return $owed;
    }

    /**
     * Uhrazený doklad se záporným zbytkem: zaplaceno a pak dobropisováno.
     *
     * @param  array{state: BillingState, outstanding: int}  $balance
     */
    private static function overpaid(array $balance): bool
    {
        return $balance['state'] === BillingState::Paid && $balance['outstanding'] < 0;
    }
}
