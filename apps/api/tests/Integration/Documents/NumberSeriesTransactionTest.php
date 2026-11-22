<?php

use App\Domain\Documents\NumberSeries\NumberSeries;
use App\Domain\Documents\Types\Invoice\InvoiceType;

/*
 * Mimo transakci by zámek řady skončil hned po dotazu a souběžná vystavení by nic neřadilo. Testy ve Feature
 * běží v obalující transakci, proto je tahle pojistka tady.
 */
it('číslo z řady mimo transakci nevezme', function () {
    expect(fn () => NumberSeries::take(new InvoiceType, 2026))
        ->toThrow(LogicException::class, 'Číslo z řady jde vzít jen v transakci vystavení.');
});
