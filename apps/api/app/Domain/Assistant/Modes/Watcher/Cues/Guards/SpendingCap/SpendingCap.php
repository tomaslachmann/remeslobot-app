<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards\SpendingCap;

/**
 * Stav stropu útraty firmy. Vrací `Hard` i pro úsporný režim s důvodem `hard_cap`. V úsporném
 * režimu s jiným důvodem nevrací `Hard`, ani když je útrata nad stropem. Volá se pod firemním
 * zámkem podnětů, v konzumentovi i v jeho transakci (ADR 0038): jen krátké čtení z databáze,
 * žádné volání ven.
 */
interface SpendingCap
{
    public function state(string $companyId): SpendingCapState;
}
