<?php

namespace App\Domain\Subscriptions\Payments\Live;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use App\Domain\Company\ReducedMode\ReducedModeReason;
use App\Domain\Company\Vat\DefaultVatCode;
use App\Domain\Documents\PriceBases\Net\NetBasis;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\VatModes\Standard\StandardMode;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Domain\Subscriptions\Overview\PaymentTerms;
use App\Domain\Subscriptions\Payments\SubscriptionPayments;
use App\Domain\Subscriptions\Plans\Plan;
use App\Domain\Subscriptions\Subscription;
use App\Domain\Subscriptions\Trial\Trial;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;

final class LivePayments extends SubscriptionPayments
{
    public function initialMode(): CompanyMode
    {
        return CompanyMode::Trial;
    }

    public function start(Plan $plan, CarbonImmutable $start, ?string $ownerId): array
    {
        // Cenový bod je jen pro pilot. Po pilotu platí jedna cena i pro původní firmy.
        return ['price_point' => null, 'minutes_included' => Trial::MINUTES, 'trial_ends_at' => Trial::endsAt($start)];
    }

    public function allows(ReducedModeReason $reason): bool
    {
        return true;
    }

    /** @throws Rejection */
    public function payment(Company $company, Subscription $subscription, LocalDate $today): ?PaymentTerms
    {
        $price = config('subscriptions.monthly_price');
        if (! is_int($price) || $price <= 0) {
            return null;
        }
        $line = new LineItem('1', $price, (new StandardMode)->name(), DefaultVatCode::STANDARD);
        $totals = DocumentTotals::compute([$line], (new NetBasis)->name(), $today, PaymentMethod::Cashless, VatRateSchedule::fromTable());

        return new PaymentTerms(
            pricePoint: $price,
            pricePointWithVat: $totals->total,
            currency: $subscription->currency,
            billingPeriod: $subscription->billing_period,
            trialEndsAt: $company->mode === CompanyMode::Trial ? $subscription->trial_ends_at : null,
        );
    }
}
