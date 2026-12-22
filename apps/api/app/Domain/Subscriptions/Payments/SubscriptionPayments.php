<?php

namespace App\Domain\Subscriptions\Payments;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use App\Domain\Company\ReducedMode\ReducedModeReason;
use App\Domain\Subscriptions\Overview\PaymentTerms;
use App\Domain\Subscriptions\Payments\Live\LivePayments;
use App\Domain\Subscriptions\Payments\Pilot\PilotPayments;
use App\Domain\Subscriptions\Plans\Plan;
use App\Domain\Subscriptions\Subscription;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;

abstract class SubscriptionPayments
{
    public const string CONFIG = 'subscriptions.payments_enabled';

    private const array MODULES = [0 => PilotPayments::class, 1 => LivePayments::class];

    public static function current(): self
    {
        return app(self::MODULES[(int) Config::boolean(self::CONFIG)]);
    }

    abstract public function initialMode(): CompanyMode;

    /** @return array{price_point: int|null, minutes_included: int, trial_ends_at: CarbonImmutable|null} */
    abstract public function start(Plan $plan, CarbonImmutable $start, ?string $ownerId): array;

    /** @throws Rejection */
    abstract public function payment(Company $company, Subscription $subscription, LocalDate $today): ?PaymentTerms;

    abstract public function allows(ReducedModeReason $reason): bool;
}
