<?php

namespace App\Domain\Documents\Messages\Reminder;

use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Tvrzení připomínky platby faktury (#53, CONTEXT: Tvrzení): číslo faktury, kolik na ní zbývá zaplatit, splatnost
 * a variabilní symbol. Číslo, splatnost a VS jsou z platebních údajů zapečetěného dokladu ({@see IssuedPayment}, týž
 * zdroj jako QR a zpráva po vystavení), zbývá ze stavu úhrady (`DocumentBilling`): po částečné platbě připomínka chce
 * jen zbytek (zakladatel 25. 11. 2026). VS jen u faktury placené na účet, týmž pravidlem jako tisk a QR
 * ({@see IssuedPayment::paysToSupplierAccount()}). Nikdy z textu modelu.
 */
final readonly class InvoiceReminderClaim implements TemplateClaim
{
    /**
     * @param  int  $number  číslo faktury, jak je na dokladu (u faktury jen číslice, ADR 0048)
     * @param  int  $outstanding  zbývá zaplatit v haléřích (CZK)
     * @param  CarbonImmutable  $dueDate  den splatnosti (půlnoc UTC)
     * @param  int|null  $variableSymbol  variabilní symbol: jen číslice bez úvodní nuly; `null`, když se neplatí na účet
     */
    private function __construct(
        public int $number,
        public int $outstanding,
        public CarbonImmutable $dueDate,
        public ?int $variableSymbol,
    ) {}

    /**
     * Tvrzení z platebních údajů dokladu `$payment` se zbytkem `$outstanding` haléřů.
     *
     * @throws LogicException doklad není v korunách, jeho číslo nebo VS není číslo bez úvodní nuly, nebo nic nezbývá
     */
    public static function of(IssuedPayment $payment, int $outstanding): self
    {
        $number = (int) $payment->documentNumber;
        $symbol = (int) $payment->variableSymbol;
        if ($payment->currency !== 'CZK' || (string) $number !== $payment->documentNumber || (string) $symbol !== $payment->variableSymbol || $outstanding <= 0) {
            throw new LogicException('Připomínku platby jde složit jen z faktury v korunách s číselným číslem a VS, na které něco zbývá.');
        }

        return new self($number, $outstanding, CarbonImmutable::parse((string) $payment->dueDate, 'UTC'), $payment->paysToSupplierAccount() ? $symbol : null);
    }
}
