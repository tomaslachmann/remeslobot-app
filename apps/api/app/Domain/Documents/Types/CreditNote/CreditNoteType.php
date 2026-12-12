<?php

namespace App\Domain\Documents\Types\CreditNote;

use App\Domain\Documents\Document;
use App\Domain\Documents\Messages\CreditNoteClaim;
use App\Domain\Documents\Messages\Issued\CreditNoteIssuedTemplate;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\Types\DocumentType;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Documents\Types\SentToCustomer;

/**
 * Dobropis (CONTEXT: Dobropis): jediný způsob, jak opravit vystavenou fakturu. Má vlastní číselnou
 * řadu a odkazuje na fakturu, kterou opravuje. Vystavuje ho `IssueCreditNote` (#54) se zrcadlem opravovaných
 * položek a sazbami ke dni plnění faktury.
 */
final readonly class CreditNoteType implements DocumentType, SentToCustomer
{
    public const string NAME = 'credit_note';

    public function name(): string
    {
        return self::NAME;
    }

    public function corrects(): string
    {
        return InvoiceType::NAME;
    }

    /** Smí být na člověka; jestli je to ten správný, ověří `CreateDocumentDraft` podle opravované faktury ({@see self::corrects()}). */
    public function allowsWithoutJob(): bool
    {
        return true;
    }

    public function sentReference(): string
    {
        return 'dobropis';
    }

    public function issuedTemplate(): string
    {
        return CreditNoteIssuedTemplate::NAME;
    }

    /** Částka vystaveného dobropisu a číslo faktury, kterou opravuje, z dokladů, ne z karty. */
    public function issuedClaims(Document $document): array
    {
        return [CreditNoteClaim::of(IssuedPayment::of($document), IssuedPayment::of(Document::query()->findOrFail($document->original_document_id)))];
    }

    /** Číslo ve tvaru faktury s předponou `D` (`D2026000015`). */
    public function documentNumber(int $year, int $number): string
    {
        return 'D'.$this->paymentReference($year, $number);
    }

    /** VS ve tvaru faktury, bez předpony `D` (`2026000015`). */
    public function paymentReference(int $year, int $number): string
    {
        return (new InvoiceType)->paymentReference($year, $number);
    }

    /**
     * Dobropis: k úhradě je rozdíl částek k úhradě faktury po opravě a před ní, takže mu stačí obecná mez
     * {@see PaymentMethod::fitsRounding()} (−50,25 Kč může dát −51 Kč). Tutéž mez vynutí už `DocumentContent`.
     */
    public function payableFits(int $total, int $payable, PaymentMethod $method): bool
    {
        return $method->fitsRounding($total, $payable);
    }

    /**
     * „Dobropis – opravný daňový doklad“ u plátce (§ 45 ZDPH), jinak „Dobropis“. Opravovanou fakturu a důvod opravy
     * tiskne blok opravy (`PrintedDocument`, #1451).
     */
    public function printedTitle(bool $vatPayer): string
    {
        return $vatPayer ? 'Dobropis – opravný daňový doklad' : 'Dobropis';
    }

    public function printedReference(): string
    {
        return 'dobropis';
    }

    public function printedAmountLabel(): string
    {
        return 'Částka dobropisu';
    }

    /** Dobropis je bez účtu a VS dodavatele (rozhodnutí zakladatele v #1451: „Ne, bez účtu a VS“). */
    public function printsPaymentDetails(): bool
    {
        return false;
    }

    /** 2: opravný daňový doklad (dobropis). */
    public function isdocCode(): int
    {
        return 2;
    }
}
