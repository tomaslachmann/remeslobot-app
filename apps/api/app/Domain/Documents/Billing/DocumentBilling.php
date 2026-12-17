<?php

namespace App\Domain\Documents\Billing;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\CreditNotes\InvoiceCredits;
use App\Domain\Documents\Customer\CustomerDocuments;
use App\Domain\Documents\Document;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Documents\Types\DocumentTypes;
use App\Support\Time\LocalDate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Stav úhrady a zbytek k úhradě dokladu i zakázky (CONTEXT: Stav úhrady; ADR 0039): jediné místo, kde se
 * z vystavených dokladů, alokací plateb a dobropisů počítá, kolik zbývá zaplatit. Čte zapečetěnou částku k úhradě
 * (`totals.payable`) a splatnost (`due_date`); na doklad nic nepíše. Volá se v kontextu firmy dokladu.
 *
 * Dobropis (doklad, jehož typ jiný doklad opravuje, `DocumentType::corrects()`) vlastní úhradu nemá: jeho částka
 * k úhradě sníží zbytek opravované faktury ({@see InvoiceCredits::credited()}), takže plně dobropisovaná faktura
 * není k úhradě (#54).
 */
final class DocumentBilling
{
    /**
     * Zbývá zaplatit v haléřích: částka k úhradě minus alokace plateb, plus dobropisy k dokladu (záporné). U konceptu
     * a u dobropisu nula. Faktura zaplacená a pak dobropisovaná má zbytek záporný (přeplatek).
     *
     * @throws LogicException když vystavený doklad nemá zapečetěnou částku k úhradě
     */
    public static function outstanding(Document $document): int
    {
        return self::remaining($document, self::allocated([$document->id]), self::credited([$document->id]));
    }

    /** Stav úhrady dokladu ke dni `$today` firmy: po splatnosti až den po `due_date`. */
    public static function state(Document $document, LocalDate $today): BillingState
    {
        return self::states([$document], $today)[$document->id];
    }

    /**
     * Stavy úhrady sady dokladů ke dni `$today` firmy ({@see self::balances()}).
     *
     * @param  list<Document>  $documents
     * @return array<string, BillingState> ID dokladu => stav
     */
    public static function states(array $documents, LocalDate $today): array
    {
        return array_map(fn (array $balance) => $balance['state'], self::balances($documents, $today));
    }

    /**
     * Stav úhrady i zbývá zaplatit sady dokladů ke dni `$today` firmy z jednoho čtení alokací a dobropisů, takže stav
     * a zbytek dokladu nikdy nejsou každý z jiné chvíle.
     *
     * @param  list<Document>  $documents
     * @return array<string, array{state: BillingState, outstanding: int}> ID dokladu => stav a zbytek v haléřích
     */
    public static function balances(array $documents, LocalDate $today): array
    {
        if ($documents === []) {
            return [];
        }
        $ids = array_map(fn (Document $document) => $document->id, $documents);
        $allocated = self::allocated($ids);
        $credited = self::credited($ids);
        $balances = [];
        foreach ($documents as $document) {
            $balances[$document->id] = ['state' => self::stateOf($document, $allocated, $credited, $today), 'outstanding' => self::remaining($document, $allocated, $credited)];
        }

        return $balances;
    }

    /**
     * Vystavené doklady zakázky s tištěným číslem pro rozpoznání dokladu a stavem úhrady.
     *
     * @return list<array{id: string, doc_type: string, number: string, state: string}>
     */
    public static function issuedFactsOfJob(string $jobId, LocalDate $today): array
    {
        $documents = self::issuedForJobs([$jobId]);

        return self::issuedFacts($documents, self::balances($documents, $today));
    }

    /**
     * Vystavené doklady bez zakázky na člověka `$personId` ({@see self::issuedForPerson()}) v tvaru
     * {@see self::issuedFactsOfJob()}; čte je zákazník o svých fakturách bez zakázky (#1919).
     *
     * @return list<array{id: string, doc_type: string, number: string, state: string}>
     */
    public static function issuedFactsForPerson(string $personId, LocalDate $today): array
    {
        $documents = self::issuedForPerson($personId);

        return self::issuedFacts($documents, self::balances($documents, $today));
    }

    /**
     * Doklady `$documents` v tvaru {@see self::issuedFactsOfJob()} se stavem z `$balances` jednoho čtení volajícího (#635).
     *
     * @param  list<Document>  $documents
     * @param  array<string, array{state: BillingState, outstanding: int}>  $balances
     * @return list<array{id: string, doc_type: string, number: string, state: string}>
     */
    public static function issuedFacts(array $documents, array $balances): array
    {
        if ($documents === []) {
            return [];
        }

        $seriesIds = array_map(fn (Document $document) => $document->series_id, $documents);
        $years = DB::table('number_series')->whereIn('id', $seriesIds)->pluck('year', 'id');
        $types = app(DocumentTypes::class);

        return array_map(function (Document $document) use ($years, $types, $balances): array {
            $year = $years->get($document->series_id);
            if (! is_numeric($year) || $document->number === null) {
                throw new LogicException('Vystavený doklad nemá číslo nebo rok řady.');
            }

            return [
                'id' => $document->id,
                'doc_type' => $document->doc_type,
                'number' => $types->get($document->doc_type)->documentNumber((int) $year, $document->number),
                'state' => $balances[$document->id]['state']->value,
            ];
        }, $documents);
    }

    /** Stav úhrady zakázky z jejích vystavených dokladů ({@see BillingState::ofJob()}). */
    public static function ofJob(string $jobId, LocalDate $today): BillingState
    {
        return self::ofJobs([$jobId], $today)[$jobId];
    }

    /**
     * Stavy úhrady zakázek `$jobIds` ({@see BillingState::ofJob()}): vystavené doklady všech zakázek jedním dotazem,
     * jejich alokace a dobropisy po jednom dalším ({@see self::states()}).
     *
     * @param  list<string>  $jobIds
     * @return array<string, BillingState> ID zakázky => stav; každá z `$jobIds`
     */
    public static function ofJobs(array $jobIds, LocalDate $today): array
    {
        $documents = self::issuedForJobs($jobIds);
        $states = self::states($documents, $today);
        $byJob = array_fill_keys($jobIds, []);
        foreach ($documents as $document) {
            $byJob[(string) $document->job_id][] = $states[$document->id];
        }

        return array_map(BillingState::ofJob(...), $byJob);
    }

    /** Má zakázka otevřený doklad, tedy vystavený k úhradě nebo po splatnosti? */
    public static function hasOpen(string $jobId, LocalDate $today): bool
    {
        return array_filter(self::states(self::issuedForJobs([$jobId]), $today), fn (BillingState $state) => $state->isOpen()) !== [];
    }

    /**
     * Vystavené doklady zakázek `$jobIds` od nejstaršího (pořadí v řetězu pečetí); sdílí je portál (#278).
     *
     * @param  list<string>  $jobIds
     * @return list<Document>
     */
    public static function issuedForJobs(array $jobIds): array
    {
        return $jobIds === [] ? [] : self::issued(Document::query()->whereIn('job_id', $jobIds));
    }

    /**
     * Vystavené doklady bez zakázky na člověka `$personId` (ADR 0002) od nejstaršího; sdílí je portál odkazu na
     * člověka (#1881). Doklady jeho zakázek sem nepatří, jen navíc `$kept`, pokud je volající vybere (portál: doklady
     * přiřazené k zakázce až po odeslání odkazem, #1918; fakta pro zákazníka #1919 je nevybírají).
     *
     * @param  Builder<Document>|null  $kept
     * @return list<Document>
     */
    public static function issuedForPerson(string $personId, ?Builder $kept = null): array
    {
        $own = CustomerDocuments::withoutJob(Document::query(), $personId);

        return self::issued($kept === null ? $own : Document::query()->where(fn (Builder $shown) => $shown
            ->whereIn('id', $own->select('id'))->orWhereIn('id', $kept->select('id'))));
    }

    /**
     * Vystavené z `$documents` od nejstaršího (pořadí v řetězu pečetí).
     *
     * @param  Builder<Document>  $documents
     * @return list<Document>
     */
    private static function issued(Builder $documents): array
    {
        return array_values($documents->where('state', Document::ISSUED)->orderBy('seal_no')->get()->all());
    }

    /**
     * @param  array<string, int>  $allocated
     * @param  array<string, int>  $credited
     */
    private static function stateOf(Document $document, array $allocated, array $credited, LocalDate $today): BillingState
    {
        if (! self::billed($document)) {
            return BillingState::None;
        }
        if (self::remaining($document, $allocated, $credited) <= 0) {
            return BillingState::Paid;
        }
        $due = $document->due_date ?? throw new LogicException('Vystavený doklad nemá splatnost.');

        return LocalDate::fromString($due)->compare($today) < 0 ? BillingState::Overdue : BillingState::Payable;
    }

    /** Vlastní úhradu má jen vystavený doklad, který jiný doklad neopravuje. */
    private static function billed(Document $document): bool
    {
        return $document->state === Document::ISSUED && app(DocumentTypes::class)->get($document->doc_type)->corrects() === null;
    }

    /**
     * Částka k úhradě minus alokace, plus dobropisy dokladu; u konceptu a dobropisu nula.
     *
     * @param  array<string, int>  $allocated  ID dokladu => součet alokací
     * @param  array<string, int>  $credited  ID dokladu => součet jeho dobropisů (záporný)
     */
    private static function remaining(Document $document, array $allocated, array $credited): int
    {
        if (! self::billed($document)) {
            return 0;
        }
        $payable = $document->totals['payable'] ?? null;
        if (! is_int($payable)) {
            throw new LogicException('Vystavený doklad nemá zapečetěnou částku k úhradě.');
        }

        try {
            return ExactAmount::sum([ExactAmount::subtract($payable, $allocated[$document->id] ?? 0), $credited[$document->id] ?? 0]);
        } catch (Rejection $overflow) {
            throw self::overflow($overflow);
        }
    }

    /**
     * Součty alokací dokladů jedním dotazem, sečtené stejnou celočíselnou aritmetikou jako součty dokladu.
     * Jen alokace platných plateb ({@see ActiveAllocations}). Portál z nich pozná uhrazenou fakturu, na kterou nic
     * nepřišlo, protože ji celou pokryl dobropis (#278).
     *
     * @param  list<string>  $documentIds
     * @return array<string, int> ID dokladu => součet alokací; doklad bez alokace chybí
     */
    public static function allocated(array $documentIds): array
    {
        $amounts = [];
        foreach (ActiveAllocations::query()->whereIn('a.document_id', $documentIds)->get(['a.document_id', 'a.amount']) as $row) {
            if (! is_string($row->document_id) || ! is_numeric($row->amount)) {
                throw new LogicException('Alokace nemá doklad nebo částku.');
            }
            $amounts[$row->document_id][] = (int) $row->amount;
        }

        try {
            return array_map(fn (array $list): int => ExactAmount::sum($list), $amounts);
        } catch (Rejection $overflow) {
            throw self::overflow($overflow);
        }
    }

    /**
     * Součty dobropisů dokladů jedním dotazem ({@see InvoiceCredits::credited()}).
     *
     * @param  list<string>  $documentIds
     * @return array<string, int>
     */
    private static function credited(array $documentIds): array
    {
        try {
            return InvoiceCredits::credited($documentIds);
        } catch (Rejection $overflow) {
            throw self::overflow($overflow);
        }
    }

    /**
     * Alokace dokladu drží v mezích jeho částky trigger `guard_payment_allocation` a dobropisy strop položek faktury:
     * přetečení je chyba dat, ne odmítnutí.
     */
    private static function overflow(Rejection $overflow): LogicException
    {
        return new LogicException('Platby nebo dobropisy dokladu přesáhly rozsah částky.', previous: $overflow);
    }
}
