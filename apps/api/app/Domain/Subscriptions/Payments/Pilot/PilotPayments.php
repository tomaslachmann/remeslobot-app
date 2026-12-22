<?php

namespace App\Domain\Subscriptions\Payments\Pilot;

use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use App\Domain\Company\ReducedMode\ReducedModeReason;
use App\Domain\Subscriptions\Overview\PaymentTerms;
use App\Domain\Subscriptions\Payments\PaymentSettings;
use App\Domain\Subscriptions\Payments\SubscriptionPayments;
use App\Domain\Subscriptions\Plans\Plan;
use App\Domain\Subscriptions\PricePoints\PricePointDraw;
use App\Domain\Subscriptions\Subscription;
use App\Domain\Users\Profile;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;

final class PilotPayments implements SubscriptionPayments
{
    public const string NAME = 'pilot';

    public function name(): string
    {
        return self::NAME;
    }

    public function initialMode(): CompanyMode
    {
        return CompanyMode::Active;
    }

    public function start(Plan $plan, CarbonImmutable $start, ?string $ownerId): array
    {
        return [
            'price_point' => $this->complimentary($ownerId) ? null : app(PricePointDraw::class)->draw($plan),
            'minutes_included' => 100, // TODO(#1639): minuty podle tarifu.
            'trial_ends_at' => null,
        ];
    }

    public function payment(Company $company, Subscription $subscription, LocalDate $today): ?PaymentTerms
    {
        return null;
    }

    public function allows(ReducedModeReason $reason): bool
    {
        return ! $reason->fromSubscription();
    }

    /** Při registraci v kontextu vlastníka, bez kopie identity ve firemním příkazu nebo události. */
    private function complimentary(?string $ownerId): bool
    {
        $digest = PaymentSettings::freeIdentity();

        return $digest !== null && $ownerId !== null && Profile::matchesVerifiedIdentity($ownerId, $digest);
    }
}
