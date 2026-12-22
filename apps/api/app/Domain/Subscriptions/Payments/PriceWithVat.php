<?php

namespace App\Domain\Subscriptions\Payments;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Vat\DefaultVatCode;
use App\Domain\Documents\PriceBases\Net\NetBasis;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\VatModes\Standard\StandardMode;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Support\Time\LocalDate;

/**
 * Cena předplatného s DPH: jediný výpočet pro přehled účtu i pro kontrolu přijaté platby (#319), přes
 * {@see DocumentTotals} (ADR 0039).
 */
final class PriceWithVat
{
    /**
     * @param  int  $net  cena v haléřích bez DPH
     * @param  LocalDate  $day  den, podle kterého se vybírá sazba
     *
     * @throws Rejection když sazba v ten den neplatí
     */
    public static function of(int $net, LocalDate $day): int
    {
        $line = new LineItem('1', $net, (new StandardMode)->name(), DefaultVatCode::STANDARD);

        return DocumentTotals::compute([$line], (new NetBasis)->name(), $day, PaymentMethod::Cashless, VatRateSchedule::fromTable())->total;
    }
}
