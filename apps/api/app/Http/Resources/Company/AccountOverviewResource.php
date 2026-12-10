<?php

namespace App\Http\Resources\Company;

use App\Domain\SpendingCap\Cap\SpendingCapState;
use App\Domain\Subscriptions\Overview\AccountSnapshot;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Přehled účtu firmy (#1630). Částky v haléřích. `minutes` a `overage_cap` jsou za měsíc minut od
 * `minutes.month_start`; minuty měsíce zatím nic nepočítá, takže `minutes.used` je zatím 0 a `month_start`
 * se neposouvá (#321). `model_spend.spent` je útrata za model v kalendářním měsíci firmy, předběžná, a `null`,
 * když ji bez kurzu ČNB nejde převést. `model_spend.state` je verdikt systému o stropu útraty (`below`,
 * `soft`: Bára šetří, `hard`: tvrdý strop, včetně úsporného režimu z útraty), ne porovnání částek: klient ho
 * z `spent` a stropů nepočítá, jen zobrazí; čte se zvlášť od částky, takže se při souběžné útratě mohou o chvíli
 * rozejít. `mode` je stav firmy, `mode_reason` důvod úsporného režimu (`trial_end`, `hard_cap`,
 * `payment_failed`), jinak `null`. `payment` je `null`, dokud jsou platby vypnuté (pilot); jinak cenový bod bez
 * DPH a s DPH, měna, období platby a konec zkušebního období, dokud trvá.
 *
 * @property AccountSnapshot $resource
 */
final class AccountOverviewResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{plan: string, minutes: array{used: int, included: int, month_start: string}, overage_cap: int, model_spend: array{spent: int|null, soft_cap: int, hard_cap: int, state: 'below'|'soft'|'hard'}, mode: 'trial'|'active'|'reduced', mode_reason: string|null, payment: array{price_point: int, price_point_with_vat: int, currency: string, billing_period: string, trial_ends_at: string|null}|null} */
    public function toArray(Request $request): array
    {
        $snapshot = $this->resource;
        $spend = $snapshot->spend;
        $payment = $snapshot->payment;

        return [
            'plan' => $snapshot->plan,
            'minutes' => [
                'used' => $snapshot->minutesUsed,
                'included' => $snapshot->minutesIncluded,
                'month_start' => $snapshot->minutesMonthStart->toIso8601String(),
            ],
            'overage_cap' => $snapshot->overageCap,
            'model_spend' => [
                'spent' => $spend->spent,
                'soft_cap' => $spend->softCap,
                'hard_cap' => $spend->hardCap,
                'state' => match ($spend->state) {
                    SpendingCapState::Below => 'below',
                    SpendingCapState::Soft => 'soft',
                    SpendingCapState::Hard => 'hard',
                },
            ],
            'mode' => $snapshot->mode->value,
            'mode_reason' => $snapshot->modeReason,
            'payment' => $payment === null ? null : [
                'price_point' => $payment->pricePoint,
                'price_point_with_vat' => $payment->pricePointWithVat,
                'currency' => $payment->currency,
                'billing_period' => $payment->billingPeriod,
                'trial_ends_at' => $payment->trialEndsAt?->toIso8601String(),
            ],
        ];
    }
}
