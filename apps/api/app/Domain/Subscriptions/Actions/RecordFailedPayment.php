<?php

namespace App\Domain\Subscriptions\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Company\Company;
use App\Domain\Subscriptions\Arrears\Arrears;
use App\Domain\Subscriptions\Events\PaymentFailed;
use App\Domain\Subscriptions\Subscription;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Platba předplatného neprošla (#320): firmě začnou lhůty ({@see Arrears}). Stav firmy se nemění, do úsporného
 * režimu ji po upozornění převede až {@see RestrictUnpaid}.
 *
 * Lhůty běží nejdřív ode dneška (ne od okamžiku pokusu, ať opožděný webhook nezkrátí čas po upozornění)
 * a nikdy dřív, než skončí, co má firma zaplacené nebo zdarma. Další neúspěšný pokus lhůty neposune
 * a hlášení o pokusu z doby před poslední přijatou platbou nic nezmění.
 *
 * Je to fakt od poskytovatele jako {@see RecordPeriodPayment}: zapisuje ho jen systém z ověřeného webhooku.
 */
final readonly class RecordFailedPayment implements Action, AlwaysConfirm, ConcernsNoCustomer, CustomerNever
{
    /** @param  string  $failedAt  okamžik neúspěšného pokusu (ISO 8601 s posunem) */
    public function __construct(
        public string $subscriptionId,
        public string $gateway,
        public string $failedAt,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::System) {
            throw new Rejection('system_required', 'Neprošlou platbu předplatného zapisuje jen systém z ověřeného webhooku poskytovatele.');
        }
        $subscription = LockedAggregate::find(Subscription::class, $this->subscriptionId);
        $now = CarbonImmutable::now();
        // Okamžik z budoucnosti (posunuté hodiny poskytovatele) by nešlo zrušit platbou, která přijde před ním.
        $failedAt = CarbonImmutable::parse($this->failedAt)->min($now);
        if ($subscription->payment_failed_at !== null || $subscription->last_paid_at?->greaterThanOrEqualTo($failedAt) === true) {
            return ['recorded' => false, 'version' => $subscription->version];
        }

        $since = $now->max($subscription->paid_period_end ?? $now)->max($subscription->trial_ends_at ?? $now);
        AggregateVersion::advance($subscription, $subscription->version);
        $subscription->update(['payment_failed_at' => $failedAt, 'unpaid_since' => $since]);
        $arrears = Arrears::of($subscription, Company::current()->timezone) ?? throw new LogicException('Neprošlá platba bez začátku lhůt.');
        $context->record(PaymentFailed::class, $subscription->id, [
            'gateway' => $this->gateway,
            'due_on' => (string) $arrears->dueOn,
            'restricted_from' => (string) $arrears->restrictedFrom,
            'version' => $subscription->version,
        ]);

        return ['recorded' => true, 'version' => $subscription->version];
    }
}
