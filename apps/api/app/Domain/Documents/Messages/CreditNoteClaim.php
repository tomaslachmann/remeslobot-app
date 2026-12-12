<?php

namespace App\Domain\Documents\Messages;

use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use LogicException;

/**
 * Tvrzení `credit_note` šablony zprávy (#1447, CONTEXT: Tvrzení): o kolik vystavený dobropis snižuje fakturu a číslo
 * faktury, kterou opravuje. Skládá ho kód z platebních údajů zapečetěných dokladů ({@see IssuedPayment}, týž zdroj
 * jako {@see InvoiceClaim}), nikdy z textu modelu. Číslo faktury je její variabilní symbol: u faktury jsou si rovné
 * (ADR 0048), takže tvrzení nenese text.
 */
final readonly class CreditNoteClaim implements TemplateClaim
{
    /**
     * @param  int  $amount  o kolik dobropis snižuje fakturu, v haléřích (kladně)
     * @param  int  $invoiceNumber  číslo opravované faktury bez úvodní nuly (rok a pořadí, ADR 0048)
     */
    private function __construct(public int $amount, public int $invoiceNumber) {}

    /** @throws LogicException doklady nejsou v korunách, dobropis nesnižuje nebo číslo faktury není číslo bez úvodní nuly */
    public static function of(IssuedPayment $credit, IssuedPayment $invoice): self
    {
        $number = (int) $invoice->documentNumber;
        if ($credit->currency !== 'CZK' || $invoice->currency !== 'CZK' || $credit->payable >= 0 || (string) $number !== $invoice->documentNumber) {
            throw new LogicException('Zprávu o dobropisu jde složit jen z dobropisu v korunách k faktuře s číselným číslem.');
        }

        return new self(-$credit->payable, $number);
    }
}
