<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards\SpendingCap;

use App\Domain\Ai\Spending\ExchangeRateMissing;
use App\Domain\Ai\Spending\MonthlySpend;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use App\Domain\Company\ReducedMode\ReducedModeReasons;
use App\Domain\Company\SpendingCaps\Thresholds\Hard\HardCapThreshold;
use App\Domain\Company\SpendingCaps\Thresholds\Soft\SoftCapThreshold;

/**
 * Stav stropu útraty firmy z její útraty za kalendářní měsíc v jejím pásmu ({@see MonthlySpend})
 * a z úsporného režimu (#1118). Strop platí od své částky včetně; částky dávají hranice útraty
 * firmy ({@see SoftCapThreshold}, {@see HardCapThreshold}, `config/ai.php`, `spending_caps`).
 *
 * Úsporný režim z útraty je `Hard` i s nulovou útratou nového měsíce, dokud se firma nevrátí.
 * V úsporném režimu z jiného důvodu útrata nad tvrdým stropem dá jen `Soft` (#662): tvrdý strop by
 * podnět pustil do ranní porady.
 *
 * Chybějící kurz ({@see ExchangeRateMissing}) nastane jen pro dny před prvním uloženým kurzem
 * (nové prostředí, než provozovatel doplní `ai:fetch-usd-rate --day`); výpadek ČNB kryje poslední
 * známý kurz. Útrata je pak neznámá, proto stav `Soft`: kód šetří, zákazník ale odpověď dostane
 * a nic nespadne. Alarm provozovateli už odeslal převod (#1117). Rozhodnutí manažera v review #1129.
 */
final readonly class CompanySpendingCap implements SpendingCap
{
    public function __construct(
        private MonthlySpend $spend,
        private ReducedModeReasons $reasons,
        private SoftCapThreshold $soft,
        private HardCapThreshold $hard,
    ) {}

    public function state(string $companyId): SpendingCapState
    {
        $company = Company::query()->findOrFail($companyId);
        $reduced = $company->mode === CompanyMode::Reduced;
        if ($reduced && $company->mode_reason !== null && $this->reasons->get($company->mode_reason)->fromSpending()) {
            return SpendingCapState::Hard;
        }
        $state = $this->bySpend($company);

        return $reduced && $state === SpendingCapState::Hard ? SpendingCapState::Soft : $state;
    }

    private function bySpend(Company $company): SpendingCapState
    {
        try {
            $hellers = $this->spend->hellers($company->id, $company->today());
        } catch (ExchangeRateMissing) {
            return SpendingCapState::Soft;
        }

        return match (true) {
            $hellers >= $this->hard->hellers() => SpendingCapState::Hard,
            $hellers >= $this->soft->hellers() => SpendingCapState::Soft,
            default => SpendingCapState::Below,
        };
    }
}
