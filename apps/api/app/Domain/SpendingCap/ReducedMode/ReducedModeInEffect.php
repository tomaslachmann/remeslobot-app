<?php

namespace App\Domain\SpendingCap\ReducedMode;

use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use App\Domain\SpendingCap\Cap\SpendingCap;
use App\Domain\SpendingCap\Cap\SpendingCapState;
use App\Support\Tenancy\CompanyContext;

/**
 * Platí pro firmu úsporný režim (CONTEXT: Úsporný režim, návrh §1.6)? Ano, když je v něm s jakýmkoli důvodem
 * (modul v `ReducedModeReasons`; zakladatel 17. 11. 2026 o prvních třech: „U všech tří (Recommended)“, orchestrátor v #323 o smazání účtu), nebo když má
 * útratu nad tvrdým stropem, kterou přepínač ještě nepřevedl do úsporného režimu ({@see SpendingCap}, `Hard`).
 * Neznámá útrata (chybí kurz) je `Soft`, úsporný režim tedy neplatí (rozhodnutí manažera v review #1129).
 *
 * Jediná definice pro místa, kde parťák v úsporném režimu model nevolá: tah zákazníka (`ReducedModeSkip`, #1121)
 * a karanténa příchozí zprávy (`Rooms\Inbox`, #1136). Stav stropu čte jen z portu {@see SpendingCap}, vlastní
 * výpočet útraty nemá. Krátké čtení z databáze v kontextu firmy, žádné volání ven.
 */
final readonly class ReducedModeInEffect
{
    public function __construct(private SpendingCap $cap) {}

    public function for(string $companyId): bool
    {
        return CompanyContext::run($companyId, fn (): bool => Company::current()->mode === CompanyMode::Reduced
            || $this->cap->state($companyId) === SpendingCapState::Hard);
    }
}
