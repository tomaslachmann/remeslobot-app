<?php

namespace App\Domain\Documents\Isdoc;

use App\Domain\Documents\Payment\IssuedPayment;
use XMLWriter;

/**
 * Platba dokladu v ISDOC 6.0.2 (`PaymentMeans`, #271) ze zapečetěných platebních údajů ({@see IssuedPayment}):
 * částka k úhradě a kód způsobu úhrady. Detail se splatností, účtem dodavatele a variabilním symbolem dostane
 * doklad s účtem; schéma ho bez účtu nedovolí, takže hotovost bez účtu ho nemá.
 */
final class IsdocPaymentMeans
{
    public static function write(XMLWriter $xml, IssuedPayment $payment): void
    {
        $xml->startElement('PaymentMeans');
        $xml->startElement('Payment');
        $xml->writeElement('PaidAmount', IsdocAmounts::money($payment->payable));
        $xml->writeElement('PaymentMeansCode', (string) $payment->method->isdocCode());
        $account = $payment->account;
        if ($account !== null) {
            $xml->startElement('Details');
            $xml->writeElement('PaymentDueDate', (string) $payment->dueDate);
            $xml->writeElement('ID', ($account->prefix === null ? '' : $account->prefix.'-').$account->number);
            $xml->writeElement('BankCode', $account->bankCode);
            $xml->writeElement('Name', '');
            $xml->writeElement('IBAN', $account->iban->value);
            $xml->writeElement('BIC', '');
            $xml->writeElement('VariableSymbol', $payment->variableSymbol);
            $xml->endElement();
        }
        $xml->endElement();
        $xml->endElement();
    }
}
