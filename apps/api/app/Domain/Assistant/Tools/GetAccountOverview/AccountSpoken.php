<?php

namespace App\Domain\Assistant\Tools\GetAccountOverview;

use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\SpendingCap\Cap\SpendingCapState;
use App\Domain\Subscriptions\Overview\AccountSnapshot;
use App\Domain\Subscriptions\Overview\PaymentTerms;
use App\Support\Time\Timezone;

/**
 * Přehled účtu ({@see AccountSnapshot}) ve tvaru, který jde modelu: částky jen ve tvaru k vyslovení
 * ({@see SpokenAmount}, holé haléře model čte jako koruny, #2059), stav stropu útraty slovem. Nic nepočítá a nic
 * nepřidává k tomu, co řekl jediný dotaz přehledu; pokyny pro model nejsou tady, ale v popisu nástroje.
 */
final class AccountSpoken
{
    /**
     * @return array{plan: string, minutes: array{included: int, counted: bool}, overage_cap: string, model_spend: array{spent: string|null, soft_cap: string, hard_cap: string, state: string}, mode: string, mode_reason: string|null, payments_enabled: bool, payment?: array{price_with_vat: string, billing_period: string, trial_ends_on: string|null}}
     */
    public static function of(AccountSnapshot $account, Timezone $timezone): array
    {
        $spoken = [
            'plan' => $account->plan,
            'minutes' => self::minutes($account),
            'overage_cap' => SpokenAmount::of($account->overageCap),
            'model_spend' => [
                'spent' => $account->spend->spent === null ? null : SpokenAmount::of($account->spend->spent),
                'soft_cap' => SpokenAmount::of($account->spend->softCap),
                'hard_cap' => SpokenAmount::of($account->spend->hardCap),
                'state' => match ($account->spend->state) {
                    SpendingCapState::Below => 'below',
                    SpendingCapState::Soft => 'soft',
                    SpendingCapState::Hard => 'hard',
                },
            ],
            'mode' => $account->mode->value,
            'mode_reason' => $account->modeReason,
            'payments_enabled' => $account->payment !== null,
        ];

        return $account->payment === null ? $spoken : [...$spoken, 'payment' => self::payment($account->payment, $timezone)];
    }

    /**
     * Minuty měsíce zatím nic nepočítá, takže `minutesUsed` je 0 jen proto, že se nic nepřičítá, ne proto, že řemeslník
     * nic nevyčerpal: takové číslo model nesmí dostat, jen kolik je v ceně a že se zatím nepočítají.
     * TODO(#321): po počítání minut z převzatých hovorů vrátit `used` a `left` (zbývá `included - used`) a `counted: true`.
     *
     * @return array{included: int, counted: bool}
     */
    private static function minutes(AccountSnapshot $account): array
    {
        return ['included' => $account->minutesIncluded, 'counted' => false];
    }

    /** @return array{price_with_vat: string, billing_period: string, trial_ends_on: string|null} */
    private static function payment(PaymentTerms $payment, Timezone $timezone): array
    {
        return [
            'price_with_vat' => SpokenAmount::of($payment->pricePointWithVat, $payment->currency),
            'billing_period' => $payment->billingPeriod,
            'trial_ends_on' => $payment->trialEndsAt === null ? null : (string) $timezone->localDate($payment->trialEndsAt),
        ];
    }
}
