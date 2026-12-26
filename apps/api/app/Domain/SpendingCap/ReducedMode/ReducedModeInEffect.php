<?php

namespace App\Domain\SpendingCap\ReducedMode;

use App\Domain\Company\Company;
use App\Domain\Company\ReducedMode\ReducedModeReason;
use App\Domain\Company\ReducedMode\ReducedModeReasons;
use App\Domain\SpendingCap\Cap\SpendingCap;
use App\Domain\SpendingCap\Cap\SpendingCapState;
use App\Support\Tenancy\CompanyContext;

/**
 * Platí pro firmu úsporný režim (CONTEXT: Úsporný režim, návrh §1.6)? Ano, když je v něm s jakýmkoli důvodem
 * (modul v `ReducedModeReasons`; zakladatel 17. 11. 2026 o prvních třech: „U všech tří (Recommended)“, orchestrátor v #323 o smazání účtu), nebo když má
 * útratu nad tvrdým stropem, kterou přepínač ještě nepřevedl do úsporného režimu ({@see SpendingCap}, `Hard`).
 * Neznámá útrata (chybí kurz) je `Soft`, úsporný režim tedy neplatí (rozhodnutí manažera v review #1129).
 *
 * Jediná definice pro místa, kde se v úsporném režimu placené volání neudělá: tah zákazníka (`ReducedModeSkip`, #1121),
 * karanténa příchozí zprávy (`Rooms\Inbox`, #1136) a čtení nahlas (`SpokenReply`, #2475). Stav stropu čte jen z portu {@see SpendingCap}, vlastní
 * výpočet útraty nemá. Krátké čtení z databáze v kontextu firmy, žádné volání ven.
 */
final readonly class ReducedModeInEffect
{
    public function __construct(private SpendingCap $cap, private ReducedModeReasons $reasons) {}

    public function for(string $companyId): bool
    {
        return $this->reason($companyId) !== null;
    }

    /** Proč úsporný režim platí: důvod, který firma ukazuje, nebo tvrdý strop ještě bez přepnutí; `null`, když neplatí. */
    public function reason(string $companyId): ?ReducedModeReason
    {
        return CompanyContext::run($companyId, function () use ($companyId): ?ReducedModeReason {
            // Důvod má firma právě v úsporném režimu (CHECK companies_mode_reason_check); nad tvrdým stropem bez přepnutí je to důvod z útraty.
            $name = Company::current()->mode_reason
                ?? ($this->cap->state($companyId) === SpendingCapState::Hard ? $this->reasons->fromSpending()[0] : null);

            return $name === null ? null : $this->reasons->get($name);
        });
    }
}
