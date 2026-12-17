<?php

namespace App\Domain\Assistant\Tools\JobDetails\Documents;

use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Document;
use App\Domain\Documents\Lines\DocumentLines;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Support\Time\LocalDate;
use Illuminate\Support\Str;
use LogicException;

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
 * TODO(#292): sjednotit převod obsahu dokladu (totals, payable, lines) s `CreditNotesRecordKind::read()` v Šuplíku, jehož
 * položky dnes nesou sazbu DPH místo ceny celé položky (review #2099 L4).
 */
final class JobDocuments
{
    /** Popis obsahu dokladu pro model, sdílený popisy obou nástrojů. */
    public const string CONTENT = 'totals (základ, DPH, celkem), payable (k úhradě), outstanding (kolik zbývá po platbách a dobropisech; záporný je přeplatek), '
        .'due_date (splatnost) a lines (položky s názvem, množstvím, jednotkou, jednotkovou cenou a cenou celé položky).';

    /** Jak smí Bára obsah dokladu říct zákazníkovi, sdílené popisy obou nástrojů. */
    public const string SAY_BY_CLAIM = 'Číslo slouží jen k rozpoznání dokladu. Částky, splatnost ani položky dokladu zákazníkovi sám nepiš: částku a splatnost řekni jen tvrzením invoice, '
        .'položky jen tvrzením invoice_lines. Za každé doplní kód celou větu i s číslem dokladu: dej ho jako samostatnou větu '
        .'a částky ani slova zbývá, doplatit či celkem kolem něj nepiš. '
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
            'lines' => self::lines($document, $payment->currency),
        ];
    }

    /**
     * Položky vystaveného dokladu v pořadí, jediný převod pro výstup nástrojů Báry i tvrzení `invoice_lines`: název
     * (jeden odstavec jako na tištěném dokladu, konce řádků z diktátu jsou mezery, review #2099 L1), množství
     * (desetinný řetězec sloupce), kód jednotky, jednotková cena a cena celé položky (`total` ze snímku součtů, s daní
     * u plátce, takže položky dají dohromady částku dokladu před zaokrouhlením hotovosti). Částky ve tvaru k vyslovení, nic se nepočítá.
     *
     * @return list<array{name: string, quantity: string, unit: string, unit_price: string, total: string}>
     */
    public static function lines(Document $document, string $currency): array
    {
        $lines = DocumentLines::of($document);

        return array_map(function (object $line, int $index) use ($document, $currency): array {
            $total = data_get($document->totals, "lines.{$index}.total");

            return [
                'name' => Str::squish($line->name),
                'quantity' => $line->quantity,
                'unit' => $line->unit,
                'unit_price' => SpokenAmount::of($line->unit_price, $currency),
                'total' => SpokenAmount::of(is_int($total) ? $total : throw new LogicException('Snímek součtů nemá částku položky dokladu.'), $currency),
            ];
        }, $lines, array_keys($lines));
    }
}
