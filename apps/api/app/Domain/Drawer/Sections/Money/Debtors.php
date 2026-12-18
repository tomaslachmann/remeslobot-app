<?php

namespace App\Domain\Drawer\Sections\Money;

use App\Domain\Assistant\Context\Dossier\OpenItems\Documents\DocumentReminders;
use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Customer\DocumentCustomer;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Drawer\Records\Invoices\InvoicesRecordKind;
use App\Domain\Drawer\Records\People\PeopleRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Support\Time\LocalDate;

/**
 * Kdo dluží (návrh 10c, příběh 136): otevřené faktury firmy ({@see IssuedInvoices::open()}), každá zvlášť, i z dřívějších
 * měsíců. Napřed po splatnosti, pak k úhradě, v obou od nejdřívější splatnosti. Ke každé zbytek a stav úhrady
 * z {@see IssuedInvoices}, číslo a částka z {@see IssuedPayment} (naráz), zákazník z {@see DocumentCustomer} (i u faktury
 * bez zakázky) a připomínky, které zákazníkovi odešly nebo mohly odejít ({@see DocumentReminders}, odesílané
 * a s neznámým stavem se počítají, stažené ne): kolik a kdy poslední.
 */
final readonly class Debtors
{
    public function __construct(private DocumentReminders $reminders) {}

    /**
     * @return list<array{invoice: string, number: string, buyer: string|null, customer: string, payable: int, outstanding: int, due_date: string, billing_state: string, days_overdue: int|null, reminders_sent: int, last_reminder_on: string|null}>
     */
    public function of(IssuedInvoices $invoices, LocalDate $today): array
    {
        $open = $invoices->open();
        usort($open, fn (Document $a, Document $b) => [self::rank($invoices->state($a)), $a->due_date, $a->seal_no] <=> [self::rank($invoices->state($b)), $b->due_date, $b->seal_no]);
        $reminders = $this->reminders->of(array_map(fn (Document $document) => $document->id, $open), PHP_INT_MAX);
        $payments = IssuedPayment::ofAll($open);

        return array_map(function (Document $document) use ($invoices, $today, $reminders, $payments): array {
            $payment = $payments[$document->id];
            $state = $invoices->state($document);
            $buyer = $document->buyer_snapshot['name'] ?? null;
            $sent = $reminders[$document->id] ?? [];
            $last = $sent === [] ? null : $sent[count($sent) - 1]['sent_on'];

            return [
                'invoice' => (new RecordAddress(InvoicesRecordKind::NAME, $document->id))->toString(),
                'number' => $payment->documentNumber,
                'buyer' => is_string($buyer) ? $buyer : null,
                'customer' => (new RecordAddress(PeopleRecordKind::NAME, DocumentCustomer::of($document)))->toString(),
                'payable' => $payment->payable,
                'outstanding' => $invoices->outstanding($document),
                'due_date' => (string) $payment->dueDate,
                'billing_state' => $state->value,
                'days_overdue' => $state === BillingState::Overdue ? intdiv($today->utcMidnight() - $payment->dueDate->utcMidnight(), 86400) : null,
                'reminders_sent' => count($sent),
                'last_reminder_on' => is_string($last) ? $last : null,
            ];
        }, $open);
    }

    /** Po splatnosti před k úhradě. */
    private static function rank(BillingState $state): int
    {
        return $state === BillingState::Overdue ? 0 : 1;
    }
}
