<?php

namespace App\Domain\Documents\Types\Invoice;

use App\Domain\Documents\Document;
use App\Domain\Documents\Internal\NumberSeries;
use App\Domain\Documents\Messages\InvoiceClaim;
use App\Domain\Documents\Messages\Issued\InvoiceIssuedTemplate;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\Types\DocumentType;
use App\Domain\Documents\Types\SentToCustomer;
use LogicException;

/** Faktura (CONTEXT: Faktura): daňový doklad za provedenou práci, žádný jiný doklad neopravuje. */
final readonly class InvoiceType implements DocumentType, SentToCustomer
{
    public const string NAME = 'invoice';

    public function name(): string
    {
        return self::NAME;
    }

    public function corrects(): ?string
    {
        return null;
    }

    /** Faktura smí být i bez zakázky, přímo na člověka (ADR 0002). */
    public function allowsWithoutJob(): bool
    {
        return true;
    }

    public function sentReference(): string
    {
        return 'fakturu';
    }

    public function issuedTemplate(): string
    {
        return InvoiceIssuedTemplate::NAME;
    }

    /** Částka, splatnost a VS z vystavené faktury. */
    public function issuedClaims(Document $document): array
    {
        return [InvoiceClaim::of(IssuedPayment::of($document))];
    }

    /**
     * Rok a pořadí doplněné nulami na 10 číslic (`2026000015`), stejné jako VS (ADR 0048). Mez pořadí hlídá už
     * řada při vystavení; výjimka tu je pojistka.
     */
    public function documentNumber(int $year, int $number): string
    {
        return $this->paymentReference($year, $number);
    }

    /** Faktura má VS rovný číslu dokladu. */
    public function paymentReference(int $year, int $number): string
    {
        if ($year < 1000 || $year > 9999 || $number < 1 || $number > NumberSeries::MAX_NUMBER) {
            throw new LogicException("Číslo {$number} roku {$year} se do čísla dokladu nevejde.");
        }

        return sprintf('%04d%06d', $year, $number);
    }

    /** Faktura: k úhradě je přesně součet zaokrouhlený na jednotku způsobu platby (v hotovosti na koruny). */
    public function payableFits(int $total, int $payable, PaymentMethod $method): bool
    {
        return $payable === ExactAmount::roundToMultiple($total, $method->roundingUnit());
    }

    /** „Faktura – daňový doklad“ u plátce, jinak „Faktura“. */
    public function printedTitle(bool $vatPayer): string
    {
        return $vatPayer ? 'Faktura – daňový doklad' : 'Faktura';
    }

    public function printedReference(): string
    {
        return 'fakturu';
    }

    public function printedAmountLabel(): string
    {
        return 'Celkem k úhradě';
    }

    public function printsPaymentDetails(): bool
    {
        return true;
    }

    /** 1: faktura, daňový doklad. */
    public function isdocCode(): int
    {
        return 1;
    }
}
