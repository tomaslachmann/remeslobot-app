<?php

namespace App\Domain\Documents\PaymentQr;

use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use LogicException;

/**
 * QR platba vystaveného dokladu (#271): jediná funkce, ze které ji dostane PDF dokladu (#272) i zpráva s fakturou
 * (#277). Řetězec skládá {@see Spayd} ze zapečetěných platebních údajů ({@see IssuedPayment}): účet dodavatele,
 * částka k úhradě, měna, splatnost, variabilní symbol a jako zpráva pro příjemce číslo dokladu.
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
        if (! $payment->paysToSupplierAccount() || $payment->payable < 1 || $payment->payable > QrPayment::MAX_AMOUNT) {
            return null;
        }
        $account = $payment->account ?? throw new LogicException('Bezhotovostní doklad nemá účet dodavatele.');

        return Spayd::encode(new QrPayment($account->iban, $payment->payable, $payment->currency, $payment->variableSymbol, $payment->dueDate, $payment->documentNumber));
    }
}
