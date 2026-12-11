<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Documents;

use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItemSource;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Company\Company;
use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Customer\CustomerDocuments;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;

/**
 * Otevřené doklady zakázky a firmy (#1517, story #1516): vystavené doklady k úhradě nebo po splatnosti a uhrazené se
 * záporným zbytkem (přeplatek po dobropisu, UC-7). Bára podle nich sama pozná, že faktura přešla do splatnosti,
 * na co se má řemeslníka zeptat a kolik připomínek už odešlo; kdy se ozvat, rozhodne ona (ADR 0044), kód jen dodá fakta.
 * Hlídač druh záznamu `invoices` číst nesmí, proto jsou doklady tady (rozhodnutí orchestrátora v #1516).
 *
 * Stav i zbytek jsou jen z {@see DocumentBilling::balances()}, číslo a zapečetěná částka z {@see IssuedPayment};
 * částky v haléřích tak, jak je dávají, nic se tu nepočítá ani nezaokrouhluje. Koncept, dobropis (stav nic) a
 * doklad uhrazený bez přeplatku (i plně dobropisovaný) ve složce nejsou. U zakázky její doklady, u člověka doklady
 * jeho zakázek i doklady na něj bez zakázky ({@see CustomerDocuments}, #1879), u firmy (porada) doklady celé
 * firmy. Napřed otevřené doklady, pak přeplatky (ve složce zůstávají, dokud je řemeslník nevyřeší, a limit nesmí
 * vytlačit dnešní dluh), v obou od nejdřívější splatnosti, nejvýš `$limit`. Kolik se jich nevešlo, nese poslední
 * položka v {@see self::NOT_SHOWN}: zdroje `OpenItems` jinou cestu k počtu nemají.
 *
 * @phpstan-import-type Focus from DossierSubject
 */
final readonly class DocumentItems implements OpenItemSource
{
    public const string NAME = 'open_documents';

    /** Pole poslední položky: kolik dalších dokladů do složky patří, ale nevešlo se. */
    public const string NOT_SHOWN = 'more_documents_not_shown';

    public function __construct(private DocumentPayments $payments, private DocumentReminders $reminders) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $now, int $limit): array
    {
        $issued = $this->issued($focus);
        if ($issued === []) {
            return [];
        }
        $timezone = Company::current()->timezone;
        $today = $timezone->localDate($now);
        $balances = DocumentBilling::balances($issued, $today);
        $belongs = [
            ...array_filter($issued, fn (Document $document) => $balances[$document->id]['state']->isOpen()),
            ...array_filter($issued, fn (Document $document) => self::overpaid($balances[$document->id])),
        ];
        $shown = array_slice($belongs, 0, $limit);
        $ids = array_map(fn (Document $document) => $document->id, $shown);
        $payments = $this->payments->of($ids, $timezone, $limit);
        $reminders = $this->reminders->of($ids, $limit);

        $items = array_map(fn (Document $document): array => [
            ...self::facts($document, $balances[$document->id], $today),
            ...(isset($payments[$document->id]) ? ['payments' => $payments[$document->id]] : []),
            ...(isset($reminders[$document->id]) ? ['reminders_sent' => $reminders[$document->id]] : []),
        ], $shown);
        $notShown = count($belongs) - count($shown);
        if ($notShown > 0) {
            $items[count($items) - 1][self::NOT_SHOWN] = $notShown;
        }

        return $items;
    }

    /**
     * Vystavené doklady subjektu od nejdřívější splatnosti.
     *
     * TODO(#297): doklad člověka s omezením zpracování vyřadit, až bude sloupec.
     * TODO(#119): u firmy čte všechny vystavené doklady, protože stav úhrady je odvozený, ne sloupec (jako `InvoiceBilling::onlyIn()`).
     *
     * @param  Focus  $focus
     * @return list<Document>
     */
    private function issued(array $focus): array
    {
        $query = Document::query()->where('state', Document::ISSUED);
        if ($focus['job_id'] !== null) {
            $query->where('job_id', $focus['job_id']);
        } elseif ($focus['person_id'] !== null) {
            CustomerDocuments::of($query, $focus['person_id']);
        } elseif (! isset($focus['company_wide'])) {
            return [];
        }

        return array_values($query->orderBy('due_date')->orderBy('seal_no')->get()->all());
    }

    /**
     * Uhrazený doklad s přeplatkem: zaplaceno a pak dobropisováno.
     *
     * @param  array{state: BillingState, outstanding: int}  $balance
     */
    private static function overpaid(array $balance): bool
    {
        return $balance['state'] === BillingState::Paid && $balance['outstanding'] < 0;
    }

    /**
     * @param  array{state: BillingState, outstanding: int}  $balance
     * @return array<string, mixed>
     */
    private static function facts(Document $document, array $balance, LocalDate $today): array
    {
        $payment = IssuedPayment::of($document);
        $buyer = $document->buyer_snapshot['name'] ?? null;

        return [
            'document_id' => $document->id,
            'number' => $payment->documentNumber,
            'type' => $document->doc_type,
            'job_id' => $document->job_id,
            'buyer' => is_string($buyer) ? $buyer : null,
            'issue_date' => $document->issue_date,
            'due_date' => (string) $payment->dueDate,
            'payable_hellers' => $payment->payable,
            'outstanding_hellers' => $balance['outstanding'],
            'currency' => $payment->currency,
            'billing_state' => $balance['state']->value,
            ...($balance['state'] === BillingState::Overdue ? ['days_overdue' => intdiv($today->utcMidnight() - $payment->dueDate->utcMidnight(), 86400)] : []),
            // Zaplaceno a pak dobropisováno: zákazníkovi se vrací, kolik ukazuje záporný zbytek (#1524).
            // TODO(#1524): kolik dobropisy ubraly (`credited_hellers`), až ho `DocumentBilling::balances()` vrátí ze
            // svého čtení; druhé čtení `InvoiceCredits::credited()` tady by mohlo nesedět se zbytkem z jiné chvíle.
            ...($balance['outstanding'] < 0 ? ['overpaid' => true] : []),
        ];
    }
}
