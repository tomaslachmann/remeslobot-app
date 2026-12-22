<?php

namespace App\Domain\Subscriptions\Payments\Pilot;

use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use App\Domain\Company\ReducedMode\ReducedModeReason;
use App\Domain\Subscriptions\Overview\PaymentTerms;
use App\Domain\Subscriptions\Payments\SubscriptionPayments;
use App\Domain\Subscriptions\Plans\Plan;
use App\Domain\Subscriptions\PricePoints\PricePointDraw;
use App\Domain\Subscriptions\Subscription;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

final class PilotPayments extends SubscriptionPayments
{
    public function __construct(private readonly PricePointDraw $draw) {}

    public function initialMode(): CompanyMode
    {
        return CompanyMode::Active;
    }

    public function start(Plan $plan, CarbonImmutable $start, ?string $ownerId): array
    {
        return [
            'price_point' => $this->complimentary($ownerId) ? null : $this->draw->draw($plan),
            'minutes_included' => 100, // Podmínky pilotu § předplatné, podle tarifu v #1639.
            'trial_ends_at' => null,
        ];
    }

    public function payment(Company $company, Subscription $subscription, LocalDate $today): ?PaymentTerms
    {
        return null;
    }

    public function allows(ReducedModeReason $reason): bool
    {
        return $reason->fromSpending();
    }

    /** Při registraci v kontextu vlastníka, bez kopie identity ve firemním příkazu nebo události. */
    private function complimentary(?string $ownerId): bool
    {
        $digest = config('subscriptions.free_pilot_identity');
        if ($ownerId === null || ! is_string($digest) || $digest === '') {
            return false;
        }

        /** @var object{kind: string, identifier: string} $identity */
        foreach (DB::table('user_identities')->where('user_id', $ownerId)->whereNotNull('verified_at')->get(['kind', 'identifier']) as $identity) {
            if (hash_equals($digest, hash_hmac('sha256', "{$identity->kind}:{$identity->identifier}", Config::string('app.key')))) {
                return true;
            }
        }

        return false;
    }
}
