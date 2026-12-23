<?php

namespace App\Domain\Documents\PaymentQr;

use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use LogicException;

/**
 * QR platba vystaveného dokladu (#271): jediné místo, ze kterého ji dostane PDF dokladu (#272), zpráva s fakturou
 * (#277) i připomínka platby ({@see self::ofOutstanding()}). Řetězec skládá {@see Spayd} ze zapečetěných platebních
 * údajů ({@see IssuedPayment}): účet dodavatele, částka k úhradě, měna, splatnost, variabilní symbol a jako zpráva pro
 * příjemce číslo dokladu.
 *
 * QR platbu řídí způsob platby, ne přítomnost účtu: hotovost ji nedostane (rozhodnutí zakladatele 22. 11. 2026),
 * ani když má doklad účet. Stejně jako účet a VS v tisku ji nedostane typ dokladu, který platební údaje nenese
 * ({@see IssuedPayment::paysToSupplierAccount()}, #1451). Nedostane ji ani doklad, jehož částku k úhradě formát nenese: nulová nebo záporná
 * (dobropis, peníze vrací dodavatel) a nad 9 999 999,99.
 */
final class DocumentQr
{
    /**
     * Řetězec SPD 1.0, nebo `null`, když doklad QR platbu nemá.
     *
     * @throws LogicException když doklad není vystavený, má poškozený snímek, nebo je bezhotovostní bez účtu
     */
    public static function of(Document $document): ?string
    {
        $payment = IssuedPayment::of($document);

        return self::encode($payment, $payment->payable);
    }

    /**
     * QR platba na zbytek `$outstanding` haléřů vystaveného dokladu pro připomínku platby (#1523; zakladatel 23. 12. 2026:
     * „Připomínka QR na zbytek, portál původní“): účet, VS, splatnost i zpráva jsou tytéž jako na dokladu, jiná je jen
     * částka. Doklad sám nese vždy {@see self::of()}. `null`, když doklad QR platbu nemá nebo částku formát nenese.
     *
     * @throws LogicException jako {@see self::of()}
     */
    public static function ofOutstanding(Document $document, int $outstanding): ?string
    {
        return self::encode(IssuedPayment::of($document), $outstanding);
    }

    private static function encode(IssuedPayment $payment, int $amount): ?string
    {
        if (! $payment->paysToSupplierAccount() || $amount < 1 || $amount > QrPayment::MAX_AMOUNT) {
            return null;
        }
        $account = $payment->account ?? throw new LogicException('Bezhotovostní doklad nemá účet dodavatele.');

        return Spayd::encode(new QrPayment($account->iban, $amount, $payment->currency, $payment->variableSymbol, $payment->dueDate, $payment->documentNumber));
    }
}
