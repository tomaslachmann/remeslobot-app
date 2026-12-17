<?php

namespace App\Domain\Assistant\Tools\JobDetails\Documents;

use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Document;
use App\Domain\Documents\Lines\DocumentLines;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Support\Time\LocalDate;

/**
 * Vystavené doklady zákazníka pro model i s obsahem (#635): u zakázky v `get_job_details` ({@see ofJob()}), bez zakázky
 * v `list_documents_without_job` ({@see of()}), stejné pravidlo pro obě cesty. Zákazníkova vlastní faktura před ním
 * není tajná (zakladatel 25. 11. 2026: „to neni idealni - zakaznik muze videt svoji fakturu.“), takže Bára vidí, co má
 * zákazník na papíře. K tvaru {@see DocumentBilling::issuedFacts()} přidá základ, DPH a celkem, částku k úhradě s větou
 * o dani, zbytek po platbách a dobropisech (záporný je přeplatek), splatnost a položky. Částky jsou ve tvaru
 * k vyslovení ({@see SpokenAmount}), zapečetěné ze snímku dokladu ({@see IssuedPayment}, {@see DocumentLines}); stav
 * i zbytek jsou z jednoho čtení {@see DocumentBilling::balances()}, nic se tu nepočítá. Doklad bez vlastní úhrady (stav
 * `none`, dobropis) zbytek nemá: jeho nula by se četla jako „zaplaceno“. Variabilní symbol ani účet sem nepatří. Co
 * Bára zákazníkovi o penězích řekne, jde dál jen přes tvrzení `invoice`. Které doklady (a jen zákazníka místnosti)
 * vybírá volající. Volá se v kontextu firmy dokladů.
 *
 * TODO(#850): sjednotit převod obsahu dokladu (totals, payable, lines) s `CreditNotesRecordKind::read()` po sloučení #2092.
 */
final class JobDocuments
{
    /** Popis obsahu dokladu pro model, sdílený popisy obou nástrojů. */
    public const string CONTENT = 'totals (základ, DPH, celkem), payable (k úhradě), outstanding (kolik zbývá po platbách a dobropisech; záporný je přeplatek), '
        .'due_date (splatnost) a lines (položky s názvem, množstvím, jednotkou a jednotkovou cenou).';

    /** Jak smí Bára obsah dokladu říct zákazníkovi, sdílené popisy obou nástrojů. */
    public const string SAY_BY_CLAIM = 'Číslo slouží jen k rozpoznání dokladu. Částky ani splatnost dokladu zákazníkovi sám nepiš, řekni je jen tvrzením invoice: hodnoty doplní kód. '
        .'Variabilní symbol ani číslo účtu sám neskládej ani neříkej.';

    /**
     * @return list<array<string, mixed>>
     */
    public static function ofJob(string $jobId, LocalDate $today): array
    {
        return self::of(DocumentBilling::issuedForJobs([$jobId]), $today);
    }

    /**
     * @param  list<Document>  $documents  vystavené doklady zákazníka místnosti
     * @return list<array<string, mixed>>
     */
    public static function of(array $documents, LocalDate $today): array
    {
        $balances = DocumentBilling::balances($documents, $today);

        return array_map(
            fn (array $facts, Document $document) => [...$facts, ...self::content($document, $balances[$document->id])],
            DocumentBilling::issuedFacts($documents, $balances),
            $documents,
        );
    }

    /**
     * @param  array{state: BillingState, outstanding: int}  $balance
     * @return array<string, mixed>
     */
    private static function content(Document $document, array $balance): array
    {
        $payment = IssuedPayment::of($document);
        $totals = $document->totals ?? [];

        return [
            'totals' => SpokenAmount::totals($totals, $payment->currency),
            ...SpokenAmount::payableField($totals, $payment->currency),
            ...($balance['state'] === BillingState::None ? [] : ['outstanding' => SpokenAmount::of($balance['outstanding'], $payment->currency)]),
            'due_date' => (string) $payment->dueDate,
            'lines' => array_map(fn (object $line) => [
                'name' => $line->name,
                'quantity' => $line->quantity,
                'unit' => $line->unit,
                'unit_price' => SpokenAmount::of($line->unit_price, $payment->currency),
            ], DocumentLines::of($document)),
        ];
    }
}
