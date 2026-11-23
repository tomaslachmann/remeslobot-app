<?php

namespace App\Domain\Documents\Billing;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Document;
use App\Domain\Documents\Totals\ExactAmount;
use App\Support\Time\LocalDate;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Stav úhrady a zbytek k úhradě dokladu i zakázky (CONTEXT: Stav úhrady; ADR 0039): jediné místo, kde se
 * z vystavených dokladů a alokací plateb počítá, kolik zbývá zaplatit. Čte zapečetěnou částku k úhradě
 * (`totals.payable`) a splatnost (`due_date`); na doklad nic nepíše. Volá se v kontextu firmy dokladu.
 */
final class DocumentBilling
{
    /**
     * Zbývá zaplatit v haléřích: částka k úhradě minus alokace plateb. U konceptu nula, u dobropisu záporná.
     *
     * @throws LogicException když vystavený doklad nemá zapečetěnou částku k úhradě
     */
    public static function outstanding(Document $document): int
    {
        return self::remaining($document, self::allocated([$document->id]));
    }

    /** Stav úhrady dokladu ke dni `$today` firmy: po splatnosti až den po `due_date`. */
    public static function state(Document $document, LocalDate $today): BillingState
    {
        return self::states([$document], $today)[$document->id];
    }

    /**
     * Stavy úhrady sady dokladů ke dni `$today` firmy; alokace všech dokladů načte jedním dotazem.
     *
     * @param  list<Document>  $documents
     * @return array<string, BillingState> ID dokladu => stav
     */
    public static function states(array $documents, LocalDate $today): array
    {
        return array_map(fn (array $balance) => $balance['state'], self::balances($documents, $today));
    }

    /**
     * Stav úhrady i zbývá zaplatit sady dokladů ke dni `$today` firmy z jednoho čtení alokací, takže stav a zbytek
     * dokladu nikdy nejsou každý z jiné chvíle.
     *
     * @param  list<Document>  $documents
     * @return array<string, array{state: BillingState, outstanding: int}> ID dokladu => stav a zbytek v haléřích
     */
    public static function balances(array $documents, LocalDate $today): array
    {
        $allocated = self::allocated(array_map(fn (Document $document) => $document->id, $documents));
        $balances = [];
        foreach ($documents as $document) {
            $balances[$document->id] = ['state' => self::stateOf($document, $allocated, $today), 'outstanding' => self::remaining($document, $allocated)];
        }

        return $balances;
    }

    /** Stav úhrady zakázky z jejích vystavených dokladů ({@see BillingState::ofJob()}). */
    public static function ofJob(string $jobId, LocalDate $today): BillingState
    {
        return self::ofJobs([$jobId], $today)[$jobId];
    }

    /**
     * Stavy úhrady zakázek `$jobIds` ({@see BillingState::ofJob()}): vystavené doklady všech zakázek jedním dotazem
     * a jejich alokace druhým ({@see self::states()}).
     *
     * @param  list<string>  $jobIds
     * @return array<string, BillingState> ID zakázky => stav; každá z `$jobIds`
     */
    public static function ofJobs(array $jobIds, LocalDate $today): array
    {
        $documents = $jobIds === [] ? [] : array_values(Document::query()->whereIn('job_id', $jobIds)->where('state', Document::ISSUED)->get()->all());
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
        return array_filter(self::jobStates($jobId, $today), fn (BillingState $state) => $state->isOpen()) !== [];
    }

    /** @return array<string, BillingState> */
    private static function jobStates(string $jobId, LocalDate $today): array
    {
        return self::states(array_values(Document::query()->where('job_id', $jobId)->where('state', Document::ISSUED)->get()->all()), $today);
    }

    /** @param  array<string, int>  $allocated */
    private static function stateOf(Document $document, array $allocated, LocalDate $today): BillingState
    {
        if ($document->state !== Document::ISSUED) {
            return BillingState::None;
        }
        if (self::remaining($document, $allocated) <= 0) {
            return BillingState::Paid;
        }
        $due = $document->due_date ?? throw new LogicException('Vystavený doklad nemá splatnost.');

        return LocalDate::fromString($due)->compare($today) < 0 ? BillingState::Overdue : BillingState::Payable;
    }

    /**
     * Částka k úhradě minus alokace dokladu; u konceptu nula.
     *
     * TODO(#54): dobropis vystavený k dokladu sníží jeho zbytek k úhradě; tady se odečte vedle alokací.
     *
     * @param  array<string, int>  $allocated  ID dokladu => součet alokací
     */
    private static function remaining(Document $document, array $allocated): int
    {
        if ($document->state !== Document::ISSUED) {
            return 0;
        }
        $payable = $document->totals['payable'] ?? null;
        if (! is_int($payable)) {
            throw new LogicException('Vystavený doklad nemá zapečetěnou částku k úhradě.');
        }

        try {
            return ExactAmount::subtract($payable, $allocated[$document->id] ?? 0);
        } catch (Rejection $overflow) {
            throw self::overflow($overflow);
        }
    }

    /**
     * Součty alokací dokladů jedním dotazem, sečtené stejnou celočíselnou aritmetikou jako součty dokladu.
     *
     * @param  list<string>  $documentIds
     * @return array<string, int> ID dokladu => součet alokací; doklad bez alokace chybí
     */
    private static function allocated(array $documentIds): array
    {
        $amounts = [];
        foreach (DB::table('payment_allocations')->whereIn('document_id', $documentIds)->get(['document_id', 'amount']) as $row) {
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

    /** Alokace dokladu drží v mezích jeho částky trigger `guard_payment_allocation`: přetečení je chyba dat, ne odmítnutí. */
    private static function overflow(Rejection $overflow): LogicException
    {
        return new LogicException('Alokace dokladu přesáhly rozsah částky.', previous: $overflow);
    }
}
