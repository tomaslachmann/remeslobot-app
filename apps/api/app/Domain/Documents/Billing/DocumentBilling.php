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
     * TODO(#54): dobropis vystavený k dokladu sníží jeho zbytek k úhradě; tady se odečte vedle alokací.
     *
     * @throws LogicException když vystavený doklad nemá zapečetěnou částku k úhradě
     */
    public static function outstanding(Document $document): int
    {
        if ($document->state !== Document::ISSUED) {
            return 0;
        }
        $payable = $document->totals['payable'] ?? null;
        if (! is_int($payable)) {
            throw new LogicException('Vystavený doklad nemá zapečetěnou částku k úhradě.');
        }

        try {
            return ExactAmount::subtract($payable, self::allocated($document->id));
        } catch (Rejection $overflow) {
            // Alokace dokladu databáze drží v mezích jeho částky (trigger `guard_payment_allocation`).
            throw new LogicException('Alokace dokladu přesáhly rozsah částky.', previous: $overflow);
        }
    }

    /** Stav úhrady dokladu ke dni `$today` firmy: po splatnosti až den po `due_date`. */
    public static function state(Document $document, LocalDate $today): BillingState
    {
        if ($document->state !== Document::ISSUED) {
            return BillingState::None;
        }
        if (self::outstanding($document) <= 0) {
            return BillingState::Paid;
        }
        $due = $document->due_date ?? throw new LogicException('Vystavený doklad nemá splatnost.');

        return LocalDate::fromString($due)->compare($today) < 0 ? BillingState::Overdue : BillingState::Payable;
    }

    /** Stav úhrady zakázky z jejích vystavených dokladů ({@see BillingState::ofJob()}). */
    public static function ofJob(string $jobId, LocalDate $today): BillingState
    {
        return BillingState::ofJob(self::states($jobId, $today));
    }

    /** Má zakázka otevřený doklad, tedy vystavený k úhradě nebo po splatnosti? */
    public static function hasOpen(string $jobId, LocalDate $today): bool
    {
        return array_filter(self::states($jobId, $today), fn (BillingState $state) => $state->isOpen()) !== [];
    }

    /** @return list<BillingState> */
    private static function states(string $jobId, LocalDate $today): array
    {
        return array_values(Document::query()->where('job_id', $jobId)->where('state', Document::ISSUED)->get()
            ->map(fn (Document $document) => self::state($document, $today))->all());
    }

    /**
     * Součet alokací dokladu stejnou celočíselnou aritmetikou jako součty dokladu.
     *
     * @throws Rejection když součet přesáhne `bigint`
     */
    private static function allocated(string $documentId): int
    {
        $amounts = DB::table('payment_allocations')->where('document_id', $documentId)->pluck('amount')->all();

        return ExactAmount::sum(array_values(array_map(fn (mixed $amount): int => is_numeric($amount) ? (int) $amount : throw new LogicException('Alokace nemá částku.'), $amounts)));
    }
}
