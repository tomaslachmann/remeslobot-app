<?php

namespace App\Domain\Subscriptions\Overview;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Spending\ExchangeRateMissing;
use App\Domain\Ai\Spending\MonthlySpend;
use App\Domain\Company\Company;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\SpendingCap\Cap\SpendingCap;
use App\Domain\SpendingCap\Thresholds\Hard\HardCapThreshold;
use App\Domain\SpendingCap\Thresholds\Soft\SoftCapThreshold;
use App\Domain\Subscriptions\Payments\SubscriptionPayments;
use App\Domain\Subscriptions\Subscription;
use App\Support\Time\LocalDate;

/**
 * Přehled účtu firmy (#1630, story #82 UC-1 a UC-2): jeden dotaz pro obrazovku Účet i pro Báru (#1631).
 * Jen čte z modulů, které čísla vedou, a nic nepočítá podruhé: předplatné ({@see Subscription}),
 * útrata modelu za měsíc ({@see MonthlySpend}), stropy útraty ({@see SoftCapThreshold},
 * {@see HardCapThreshold}) a jejich stav ({@see SpendingCap}), stav firmy a důvod úsporného režimu
 * (`companies.mode`). Cenu s DPH k zobrazení spočítá jediný výpočet peněz ({@see DocumentTotals}).
 *
 * Volá se v kontextu firmy (`CompanyContext::run`): krátké čtení z databáze, žádné volání ven, nic nezapisuje.
 */
final readonly class AccountOverview
{
    public function __construct(
        private MonthlySpend $spend,
        private SpendingCap $cap,
        private SoftCapThreshold $soft,
        private HardCapThreshold $hard,
    ) {}

    /** @throws Rejection když základní sazba DPH dnes neplatí (chybí v `vat_rates`) */
    public function of(Company $company): AccountSnapshot
    {
        $subscription = Subscription::query()->sole();
        $today = $company->today();

        return new AccountSnapshot(
            plan: $subscription->plan,
            // TODO(#321): minuty měsíce zatím nic nepočítá, `minutes_used_month` a `minutes_month_start` se neposouvají.
            minutesUsed: $subscription->minutes_used_month,
            minutesIncluded: $subscription->minutes_included,
            minutesMonthStart: $subscription->minutes_month_start,
            overageCap: $subscription->overage_cap,
            // Stav stropu je verdikt `SpendingCap` (zahrnuje i úsporný režim z útraty), ne porovnání částek; čte se zvlášť od útraty.
            spend: new ModelSpend($this->spentThisMonth($company, $today), $this->soft->hellers(), $this->hard->hellers(), $this->cap->state($company->id)),
            mode: $company->mode,
            modeReason: $company->mode_reason,
            payment: app(SubscriptionPayments::class)->payment($company, $subscription, $today),
        );
    }

    /** Útrata za model od prvního dne měsíce firmy; bez kurzu ČNB neznámá (`null`), nic se neodhaduje. */
    private function spentThisMonth(Company $company, LocalDate $today): ?int
    {
        try {
            return $this->spend->hellers($company->id, $today);
        } catch (ExchangeRateMissing) {
            return null;
        }
    }
}
