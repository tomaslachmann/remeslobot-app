<?php

namespace App\Domain\Subscriptions\Payments\Live;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use App\Domain\Company\ReducedMode\ReducedModeReason;
use App\Domain\Subscriptions\Overview\PaymentTerms;
use App\Domain\Subscriptions\Payments\PaymentSettings;
use App\Domain\Subscriptions\Payments\PriceWithVat;
use App\Domain\Subscriptions\Payments\SubscriptionPayments;
use App\Domain\Subscriptions\Plans\Plan;
use App\Domain\Subscriptions\Subscription;
use App\Domain\Subscriptions\Trial\Trial;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;

final class LivePayments implements SubscriptionPayments
{
    public const string NAME = 'live';

    public function name(): string
    {
        return self::NAME;
    }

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
    public function payment(Company $company, Subscription $subscription, LocalDate $today): PaymentTerms
    {
        $price = PaymentSettings::monthlyPrice();

        return new PaymentTerms(
            pricePoint: $price,
            pricePointWithVat: PriceWithVat::of($price, $today),
            currency: $subscription->currency,
            billingPeriod: $subscription->billing_period,
            trialEndsAt: $company->mode === CompanyMode::Trial ? $subscription->trial_ends_at : null,
        );
    }
}
