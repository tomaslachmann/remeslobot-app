<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Documents;

use App\Domain\Assistant\Context\Dossier\OpenItems\NotShown;
use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItemSource;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Assistant\Modes\Watcher\Cues\InvoiceOverdue\OverdueInvoices;
use App\Domain\Company\Company;
use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Document;
use App\Domain\Documents\Messages\Reminder\DocumentReminders;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Rules\Activities\Activities;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;

/**
 * Otevřené doklady zakázky a firmy (#1517, story #1516): vystavené doklady k úhradě nebo po splatnosti a uhrazené se
 * záporným zbytkem (přeplatek po dobropisu, UC-7; kde a jak dlouho, říká {@see DocumentOverpayments}, #1524). Bára
 * podle nich sama pozná, že faktura přešla do splatnosti, na co se má řemeslníka zeptat a kolik připomínek už
 * odešlo; kdy se ozvat, rozhodne ona (ADR 0044), kód jen dodá fakta.
 * Hlídač druh záznamu `invoices` číst nesmí, proto jsou doklady tady (rozhodnutí orchestrátora v #1516).
 *
 * Stav i zbytek jsou jen z {@see DocumentBilling::balances()}, číslo a zapečetěná částka z {@see IssuedPayment};
 * nic se tu nepočítá ani nezaokrouhluje. Částky jdou modelu ve tvaru k vyslovení ({@see SpokenAmount}, #2059):
 * k úhradě s větou o dani (`payable`, chybí, když o dani nejde říct pravdivou větu, jako u nabídek), zbytek
 * (`outstanding`, jen když je kladný: u přeplatku je jen `overpaid`, aby nezaznělo „zbývá -2 000 Kč“) a přeplatek
 * jako peníze, které se platí nebo vrací, bez věty o dani. Koncept, dobropis (stav nic) a
 * doklad uhrazený bez přeplatku (i plně dobropisovaný) ve složce nejsou. U zakázky její doklady, u člověka doklady
 * jeho zakázek i doklady na něj bez zakázky ({@see CustomerDocuments}, #1879), u firmy (porada) doklady celé
 * firmy. Napřed otevřené doklady, pak přeplatky (limit nesmí vytlačit dnešní dluh), v obou od nejdřívější
 * splatnosti, nejvýš `$limit`. Doklady po splatnosti porada nedostane, když má firma jejich hlídání vypnuté
 * ({@see OverdueInvoices}, #2540); u zakázky a člověka zůstávají, tam se Bára zamýšlí z jiného důvodu a fakta
 * potřebuje. Kolik se jich nevešlo, nese poslední položka v {@see self::NOT_SHOWN} ({@see NotShown}).
 *
 * @phpstan-import-type Focus from DossierSubject
 */
final readonly class DocumentItems implements OpenItemSource
{
    public const string NAME = 'open_documents';

    /** Pole poslední položky: kolik dalších dokladů do složky patří, ale nevešlo se. */
    public const string NOT_SHOWN = 'more_documents_not_shown';

    public function __construct(private DocumentPayments $payments, private DocumentReminders $reminders, private DocumentOverpayments $overpayments, private Activities $activities) {}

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
        $overpaid = $this->overpayments->of($focus, $issued, $balances, $now);
        $unwatched = isset($focus['company_wide']) && ! $this->activities->enabled(OverdueInvoices::NAME);
        $belongs = [
            ...array_filter($issued, fn (Document $document) => $balances[$document->id]['state']->isOpen() && ! ($unwatched && $balances[$document->id]['state'] === BillingState::Overdue)),
            ...array_filter($issued, fn (Document $document) => isset($overpaid[$document->id])),
        ];
        $shown = array_slice($belongs, 0, $limit);
        $ids = array_map(fn (Document $document) => $document->id, $shown);
        $payments = $this->payments->of($ids, $timezone, $limit);
        $reminders = $this->reminders->of($ids, $limit);

        $items = array_map(fn (Document $document): array => [
            ...self::facts($document, $balances[$document->id], $today, $overpaid[$document->id] ?? null),
            ...(isset($payments[$document->id]) ? ['payments' => $payments[$document->id]] : []),
            ...(isset($reminders[$document->id]) ? ['reminders_sent' => $reminders[$document->id]] : []),
        ], $shown);

        return NotShown::mark($items, count($belongs), self::NOT_SHOWN);
    }

    /**
     * Vystavené doklady subjektu od nejdřívější splatnosti, bez dokladů vymazaných zákazníků ({@see FocusDocuments}).
     *
     * TODO(#119): u firmy čte všechny vystavené doklady, protože stav úhrady je odvozený, ne sloupec (jako `InvoiceBilling::onlyIn()`).
     *
     * @param  Focus  $focus
     * @return list<Document>
     */
    private function issued(array $focus): array
    {
        $query = FocusDocuments::of($focus, Document::query()->where('state', Document::ISSUED));
        if ($query === null) {
            return [];
        }

        return array_values($query->orderBy('due_date')->orderBy('seal_no')->get()->all());
    }

    /**
     * @param  array{state: BillingState, outstanding: int}  $balance
     * @param  int|null  $overpaid  kolik řemeslník zákazníkovi dluží v haléřích ({@see DocumentOverpayments}); `null` = nic
     * @return array<string, mixed>
     */
    private static function facts(Document $document, array $balance, LocalDate $today, ?int $overpaid): array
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
            ...SpokenAmount::payableField($document->totals ?? [], $payment->currency),
            ...($balance['outstanding'] > 0 ? ['outstanding' => SpokenAmount::of($balance['outstanding'], $payment->currency)] : []),
            'billing_state' => $balance['state']->value,
            ...($balance['state'] === BillingState::Overdue ? ['days_overdue' => intdiv($today->utcMidnight() - $payment->dueDate->utcMidnight(), 86400)] : []),
            ...($overpaid === null ? [] : ['overpaid' => SpokenAmount::of($overpaid, $payment->currency)]),
        ];
    }
}
