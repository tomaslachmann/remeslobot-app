<?php

namespace App\Domain\Exports;

/**
 * Port nabídky poslání balíku pro účetní (#2442): hotový balík, který vznikl sám ({@see CompanyExport::$offers_sending}),
 * se místo oznámení nabídne první pracovní den ráno. Kdy a jak, ví parťák.
 */
interface PackOffers
{
    /** Naplánuje nabídku hotového balíku `$export`; opakované volání druhou nezaloží. */
    public function schedule(CompanyExport $export): void;
}
