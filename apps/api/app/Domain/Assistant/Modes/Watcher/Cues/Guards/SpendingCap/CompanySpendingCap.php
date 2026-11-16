<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards\SpendingCap;

use App\Domain\Ai\Spending\ExchangeRateMissing;
use App\Domain\Ai\Spending\MonthlySpend;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use App\Domain\Company\ReducedMode\ReducedModeReasons;
use Illuminate\Support\Facades\Config;

/**
 * Stav stropu útraty firmy z její útraty za kalendářní měsíc v jejím pásmu ({@see MonthlySpend})
 * a z úsporného režimu (#1118). Strop platí od své částky včetně (`config/ai.php`, `spending_caps`).
 *
 * Úsporný režim z útraty je `Hard` i s nulovou útratou nového měsíce, dokud se firma nevrátí.
 * V úsporném režimu z jiného důvodu útrata nad tvrdým stropem dá jen `Soft` (#662): tvrdý strop by
 * podnět pustil do ranní porady. Chybějící kurz ({@see ExchangeRateMissing}) stav nezná: firma
 * zůstane pod stropem, zákazník kvůli chybě provozu nepřijde o odpověď a provozovateli už odešel alarm.
 */
final readonly class CompanySpendingCap implements SpendingCap
{
    public function __construct(private MonthlySpend $spend, private ReducedModeReasons $reasons) {}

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
            return SpendingCapState::Below;
        }

        return match (true) {
            $hellers >= Config::integer('ai.spending_caps.hard_crowns') * 100 => SpendingCapState::Hard,
            $hellers >= Config::integer('ai.spending_caps.soft_crowns') * 100 => SpendingCapState::Soft,
            default => SpendingCapState::Below,
        };
    }
}
