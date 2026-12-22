<?php

namespace App\Domain\Subscriptions\Payments;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use App\Domain\Company\ReducedMode\ReducedModeReason;
use App\Domain\Subscriptions\Overview\PaymentTerms;
use App\Domain\Subscriptions\Plans\Plan;
use App\Domain\Subscriptions\Subscription;
use App\Support\Registry\Named;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;

interface SubscriptionPayments extends Named
{
    public const string CONFIG = 'subscriptions.payments_enabled';

    public function initialMode(): CompanyMode;

    /** @return array{price_point: int|null, minutes_included: int, trial_ends_at: CarbonImmutable|null} */
    public function start(Plan $plan, CarbonImmutable $start, ?string $ownerId): array;

    /** @throws Rejection */
    public function payment(Company $company, Subscription $subscription, LocalDate $today): ?PaymentTerms;

    public function allows(ReducedModeReason $reason): bool;
}
