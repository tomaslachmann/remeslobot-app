<?php

namespace App\Domain\Documents\Payment;

use App\Domain\Company\BankAccounts\CzechAccountNumber;
use App\Domain\Company\BankAccounts\InvalidAccountNumber;
use App\Domain\Documents\Document;
use App\Domain\Documents\PaymentQr\DocumentQr;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\Types\DocumentTypes;
use App\Support\Time\LocalDate;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Platební údaje vystaveného dokladu (#271): způsob platby, částka k úhradě, měna, splatnost, číslo dokladu,
 * variabilní symbol a účet dodavatele. Čte jen zapečetěné: snímek vystavení, měnu položek a rok neměnné číselné
 * řady. Je to jediné místo, odkud je berou QR platba ({@see DocumentQr}) i ISDOC,
 * takže se s dokladem ani spolu nerozejdou. Volá se v kontextu firmy dokladu.
 *
 * Číslo dokladu a VS dává typ dokladu (`documentNumber()`, `paymentReference()`, ADR 0048).
 */
final readonly class IssuedPayment
{
    /**
     * @param  int  $payable  částka k úhradě v haléřích; u dobropisu záporná
     * @param  CzechAccountNumber|null  $account  účet dodavatele ze snímku; `null` u hotovosti bez účtu
     * @param  bool  $typeCarriesPaymentDetails  typ dokladu nese platební údaje (`DocumentType::printsPaymentDetails()`)
     */
    private function __construct(
        public PaymentMethod $method,
        public int $payable,
        public string $currency,
        public LocalDate $dueDate,
        public string $documentNumber,
        public string $variableSymbol,
        public ?CzechAccountNumber $account,
        private bool $typeCarriesPaymentDetails,
    ) {}

    /**
     * Nese doklad platební údaje na účet dodavatele (účet, VS v tisku a QR platbu)? Jediné pravidlo pro tisk
     * i QR (review #1451): platí se na účet a typ dokladu platební údaje nese (dobropis ne, peníze vrací dodavatel).
     */
    public function paysToSupplierAccount(): bool
    {
        return $this->method->paysToAccount() && $this->typeCarriesPaymentDetails;
    }

    /** @throws LogicException když doklad není vystavený nebo je jeho snímek poškozený */
    public static function of(Document $document): self
    {
        return self::ofAll([$document])[$document->id];
    }

    /**
     * Platební údaje vystavených dokladů `$documents` naráz ({@see self::of()}): rok řad a měny položek dvěma dotazy
     * místo dvou na každý doklad (přihrádka Peníze čte celé seznamy faktur).
     *
     * @param  list<Document>  $documents
     * @return array<string, self> ID dokladu => platební údaje
     *
     * @throws LogicException když některý doklad není vystavený nebo je jeho snímek poškozený
     */
    public static function ofAll(array $documents): array
    {
        if ($documents === []) {
            return [];
        }
        $years = DB::table('number_series')->whereIn('id', array_map(fn (Document $document) => $document->series_id, $documents))->pluck('year', 'id');
        $currencies = DB::table('document_lines')->whereIn('document_id', array_map(fn (Document $document) => $document->id, $documents))->pluck('currency', 'document_id');
        $types = app(DocumentTypes::class);
        $all = [];
        foreach ($documents as $document) {
            $payable = $document->totals['payable'] ?? null;
            if ($document->state !== Document::ISSUED || $document->number === null || $document->due_date === null || $document->payment_method === null || ! is_int($payable)) {
                throw new LogicException('Platební údaje má jen vystavený doklad.');
            }
            $year = $years->get($document->series_id);
            $currency = $currencies->get($document->id);
            if (! is_numeric($year) || ! is_string($currency)) {
                throw new LogicException('Vystavený doklad nemá rok řady nebo položky.');
            }
            $type = $types->get($document->doc_type);
            $all[$document->id] = new self(
                PaymentMethod::from($document->payment_method),
                $payable,
                $currency,
                LocalDate::fromString($document->due_date),
                $type->documentNumber((int) $year, $document->number),
                $type->paymentReference((int) $year, $document->number),
                self::account($document->supplier_snapshot['bank_account'] ?? null),
                $type->printsPaymentDetails(),
            );
        }

        return $all;
    }

    /**
     * Tisknuté číslo vystaveného dokladu `$document` bez platebních údajů (předmět e-mailu, #2007): chybějící splatnost,
     * způsob platby ani měna ho neshodí. `null`, když doklad není vystavený nebo nemá číslo či rok řady.
     */
    public static function numberOf(Document $document): ?string
    {
        if ($document->state !== Document::ISSUED || $document->number === null) {
            return null;
        }
        $year = self::year($document);

        return $year === null ? null : app(DocumentTypes::class)->get($document->doc_type)->documentNumber($year, $document->number);
    }

    /** Rok neměnné číselné řady dokladu `$document`; `null`, když ho řada nemá. */
    private static function year(Document $document): ?int
    {
        $year = DB::table('number_series')->where('id', $document->series_id)->value('year');

        return is_numeric($year) ? (int) $year : null;
    }

    /** Účet ze snímku dodavatele (`BankAccount::snapshot()`): české číslo a IBAN, který k němu patří. */
    private static function account(mixed $snapshot): ?CzechAccountNumber
    {
        if ($snapshot === null) {
            return null;
        }
        if (! is_array($snapshot) || ! is_string($snapshot['number'] ?? null) || ! is_string($snapshot['iban'] ?? null)) {
            throw new LogicException('Účet ve snímku dodavatele nemá číslo a IBAN.');
        }

        try {
            $account = CzechAccountNumber::parse($snapshot['number']);
        } catch (InvalidAccountNumber) {
            throw new LogicException('Účet ve snímku dodavatele není platné české číslo účtu.');
        }

        return $account->iban->value === $snapshot['iban'] ? $account : throw new LogicException('IBAN ve snímku dodavatele nepatří k číslu účtu.');
    }
}
