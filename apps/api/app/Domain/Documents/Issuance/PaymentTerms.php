<?php

namespace App\Domain\Documents\Issuance;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Rejection;
use App\Domain\Company\BankAccounts\BankAccount;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Support\Time\LocalDate;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Platební podmínky dokladu (#271, rozhodnutí zakladatele 22. 11. 2026): způsob platby, lhůta splatnosti ve dnech
 * od dne vystavení a bankovní účet firmy, na který se platí. Splatnost (CONTEXT: Splatnost) je den vystavení plus
 * lhůta a zapečetí se do dokladu se způsobem platby; účet jde do snímku dodavatele. Hotovost QR platbu nedostane.
 *
 * Účet je výchozí účet firmy, pokud řemeslník u dokladu nezvolí jiný ({@see self::resolve()}). Je v otisku
 * náhledu, takže změnu výchozího účtu mezi náhledem a vystavením vystavení odmítne. Bezhotovostní doklad bez účtu
 * vzniknout nemůže; hotovostní účet mít může i nemusí. Totéž hlídá CHECK `documents_cashless_bank_account_check`.
 *
 * Lhůta je vstup vystavení s výchozími 14 dny. Mez lhůty hlídá i CHECK `documents_due_date_check`. Bára lhůtu
 * a způsob platby pošle z věty nebo paměti, jinak je vezme z poslední faktury zákazníka (`CustomerPaymentTerms`, #1513).
 */
final readonly class PaymentTerms
{
    /** Kód odmítnutí bezhotovostní platby bez účtu firmy. */
    public const string BANK_ACCOUNT_REQUIRED = 'bank_account_required';

    /** Výchozí způsob platby faktury (zakladatel 22. 11. 2026); jediná definice spolu s {@see self::DEFAULT_DUE_DAYS}. */
    public const PaymentMethod DEFAULT_METHOD = PaymentMethod::Cashless;

    /** Výchozí lhůta splatnosti ve dnech (zakladatel 22. 11. 2026). */
    public const int DEFAULT_DUE_DAYS = 14;

    /** Nejdelší lhůta splatnosti ve dnech; stejnou mez hlídá CHECK `documents_due_date_check`. */
    public const int MAX_DUE_DAYS = 365;

    /**
     * @param  int  $dueDays  lhůta splatnosti ve dnech od dne vystavení; 0 = splatné v den vystavení
     * @param  array{number: string, iban: string}|null  $bankAccount  účet ve tvaru snímku ({@see BankAccount::snapshot()})
     *
     * @throws Rejection `invalid_due_term`, když je lhůta záporná nebo delší než {@see self::MAX_DUE_DAYS};
     *                   `bank_account_required` u bezhotovostní platby bez účtu
     */
    public function __construct(public PaymentMethod $method, public int $dueDays = self::DEFAULT_DUE_DAYS, public ?array $bankAccount = null)
    {
        if ($dueDays < 0 || $dueDays > self::MAX_DUE_DAYS) {
            throw new Rejection('invalid_due_term', 'Lhůta splatnosti musí být 0 až 365 dní.', ['due_days' => $dueDays]);
        }
        if ($method === PaymentMethod::Cashless && $bankAccount === null) {
            throw new Rejection(self::BANK_ACCOUNT_REQUIRED, 'Bezhotovostní doklad potřebuje bankovní účet firmy. Přidej účet, nebo vystav doklad v hotovosti.');
        }
    }

    /**
     * Podmínky s účtem `$bankAccountId` firmy z kontextu, bez něj s výchozím účtem firmy (bez účtu `null`).
     *
     * Zvolený účet, který firma mezitím odebrala, vystavení odmítne kódem (přímo i ze schválené karty), takže
     * exekutor návrhů dostane výsledek, ne výjimku.
     *
     * @throws Rejection `invalid_due_term`, `bank_account_required` ({@see self::__construct()}); `bank_account_removed`
     *                   ({@see BankAccount::chosen()})
     * @throws ModelNotFoundException když účet `$bankAccountId` firma nemá (HTTP 404, {@see AggregateLookup})
     */
    public static function resolve(PaymentMethod $method, int $dueDays, ?string $bankAccountId): self
    {
        $account = $bankAccountId === null ? BankAccount::defaultAccount() : BankAccount::chosen($bankAccountId);

        return new self($method, $dueDays, $account?->snapshot());
    }

    /** Den splatnosti: den vystavení plus lhůta v kalendářních dnech, takže změna času den neposune. */
    public function dueDate(LocalDate $issueDate): LocalDate
    {
        return $issueDate->plusDays($this->dueDays);
    }

    /**
     * Podmínky v otisku náhledu ({@see DocumentContent::digest()}).
     *
     * @return array{payment_method: string, due_days: int, bank_account: array{number: string, iban: string}|null}
     */
    public function toArray(): array
    {
        return ['payment_method' => $this->method->value, 'due_days' => $this->dueDays, 'bank_account' => $this->bankAccount];
    }
}
