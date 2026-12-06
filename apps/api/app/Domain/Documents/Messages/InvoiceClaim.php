<?php

namespace App\Domain\Documents\Messages;

use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Tvrzení `invoice` šablony zprávy (#277, CONTEXT: Tvrzení): částka k úhradě, variabilní symbol a splatnost vystavené
 * faktury a jestli se platí na účet (QR platba v portálu je jen tehdy, #278). Skládá ho kód z platebních údajů
 * zapečetěného dokladu ({@see IssuedPayment}, týž zdroj jako QR a ISDOC), nikdy z textu modelu.
 */
final readonly class InvoiceClaim implements TemplateClaim
{
    /**
     * @param  int  $payable  částka k úhradě v haléřích
     * @param  int  $variableSymbol  variabilní symbol: jen číslice bez úvodní nuly (rok a pořadí, ADR 0048)
     * @param  CarbonImmutable  $dueDate  den splatnosti (půlnoc UTC)
     */
    private function __construct(
        public int $payable,
        public int $variableSymbol,
        public CarbonImmutable $dueDate,
        public bool $paysToAccount,
    ) {}

    /** @throws LogicException doklad není v korunách nebo jeho VS není číslo bez úvodní nuly */
    public static function of(IssuedPayment $payment): self
    {
        $symbol = (int) $payment->variableSymbol;
        if ($payment->currency !== 'CZK' || (string) $symbol !== $payment->variableSymbol) {
            throw new LogicException('Zprávu o faktuře jde složit jen z dokladu v korunách s číselným VS.');
        }

        return new self($payment->payable, $symbol, CarbonImmutable::parse((string) $payment->dueDate, 'UTC'), $payment->paysToSupplierAccount());
    }
}
