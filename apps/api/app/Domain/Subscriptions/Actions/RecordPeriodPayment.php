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
use App\Domain\Subscriptions\Events\PeriodPaid;
use App\Domain\Subscriptions\Gateways\PaymentGateway;
use App\Domain\Subscriptions\Payments\PaymentSettings;
use App\Domain\Subscriptions\Payments\PriceWithVat;
use App\Domain\Subscriptions\Periods\BillingPeriods;
use App\Domain\Subscriptions\Subscription;
use Carbon\CarbonImmutable;

/**
 * Přijatá platba otevře firmě předplacené období (#319). Platba předem prodlouží konec období,
 * které ještě běží, a jeho začátek nechá; jinak období začíná okamžikem platby, i když webhook přišel
 * pozdě. Délku určí zaplacené období platby. Částka musí být přesně cena období s DPH ke dni platby.
 * TODO(#321): doplatek nad minuty v ceně tuhle kontrolu rozšíří. Minuty nemění: jsou měsíční i při roční platbě a jejich měsíc vede
 * `minutes_month_start`. Stav firmy (`companies.mode`) taky ne: návrat z úsporného režimu po
 * zaplacení je #320.
 *
 * Je to fakt od poskytovatele, ne vůle z rozhovoru: zapisuje ho jen systém z webhooku s ověřeným
 * podpisem ({@see PaymentGateway}). Tutéž platbu doručenou znovu zastaví
 * idempotenční klíč `Actions::run` složený z poskytovatele a ID platby, i v souběhu.
 * Předplatné jiné firmy je 404.
 */
final readonly class RecordPeriodPayment implements Action, AlwaysConfirm, ConcernsNoCustomer, CustomerNever
{
    /**
     * @param  string  $gateway  jméno poskytovatele, který platbu přijal
     * @param  string  $billingPeriod  zaplacené období platby (jméno z registru {@see BillingPeriods})
     * @param  int  $amount  stržená částka v haléřích
     * @param  string  $paidAt  okamžik platby (ISO 8601 s posunem)
     */
    public function __construct(
        public string $subscriptionId,
        public string $gateway,
        public string $billingPeriod,
        public int $amount,
        public string $currency,
        public string $paidAt,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::System) {
            throw new Rejection('system_required', 'Platbu předplatného zapisuje jen systém z ověřeného webhooku poskytovatele.');
        }
        $period = app(BillingPeriods::class)->get($this->billingPeriod);
        $subscription = LockedAggregate::find(Subscription::class, $this->subscriptionId);
        if ($this->currency !== $subscription->currency) {
            throw new Rejection('payment_currency_mismatch', 'Platba je v jiné měně než předplatné.');
        }

        $timezone = Company::current()->timezone;
        $paidAt = CarbonImmutable::parse($this->paidAt);
        if ($this->amount !== PriceWithVat::of($period->price(PaymentSettings::monthlyPrice()), $timezone->localDate($paidAt))) {
            throw new Rejection('payment_amount_mismatch', 'Zaplacená částka neodpovídá ceně období.');
        }

        $runningUntil = $subscription->paid_period_end?->greaterThan($paidAt) === true ? $subscription->paid_period_end : null;
        $start = ($runningUntil ?? $paidAt)->setTimezone($timezone->name);
        $end = $period->endsAt($start);

        AggregateVersion::advance($subscription, $subscription->version);
        $subscription->update(['paid_period_start' => $runningUntil === null ? $start : $subscription->paid_period_start, 'paid_period_end' => $end]);
        $context->record(PeriodPaid::class, $subscription->id, [
            'gateway' => $this->gateway,
            'billing_period' => $period->name(),
            'amount' => $this->amount,
            'currency' => $this->currency,
            'period_start' => (string) $timezone->localDate($start),
            'period_end' => (string) $timezone->localDate($end),
            'version' => $subscription->version,
        ]);

        return ['version' => $subscription->version, 'period_start' => $start->toIso8601String(), 'paid_period_end' => $end->toIso8601String()];
    }
}
