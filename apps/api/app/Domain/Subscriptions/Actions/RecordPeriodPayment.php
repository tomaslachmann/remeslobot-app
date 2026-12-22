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
use App\Domain\Subscriptions\Periods\BillingPeriods;
use App\Domain\Subscriptions\Subscription;
use Carbon\CarbonImmutable;

/**
 * Přijatá platba otevře firmě předplacené období (#319). Období navazuje na konec toho, které
 * ještě běží (platba předem ho prodlouží, nezkrátí), jinak začíná okamžikem platby; délku určí
 * zaplacené období platby. Minuty nemění: jsou měsíční i při roční platbě a jejich měsíc vede
 * `minutes_month_start`. Stav firmy (`companies.mode`) taky ne: návrat z úsporného režimu po
 * zaplacení je #320.
 *
 * Je to fakt od poskytovatele, ne vůle z rozhovoru: zapisuje ho jen systém z webhooku s ověřeným
 * podpisem ({@see PaymentGateway}). Tutéž událost poskytovatele doručenou znovu zastaví
 * idempotenční klíč `Actions::run` složený z poskytovatele a ID události, i v souběhu.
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
        if ($this->amount <= 0) {
            throw new Rejection('invalid_payment_amount', 'Zaplacená částka musí být kladná.');
        }
        $period = app(BillingPeriods::class)->get($this->billingPeriod);
        $subscription = LockedAggregate::find(Subscription::class, $this->subscriptionId);
        if ($this->currency !== $subscription->currency) {
            throw new Rejection('payment_currency_mismatch', 'Platba je v jiné měně než předplatné.');
        }

        $timezone = Company::current()->timezone;
        $paidAt = CarbonImmutable::parse($this->paidAt);
        $running = $subscription->paid_period_end;
        $start = ($running !== null && $running->greaterThan($paidAt) ? $running : $paidAt)->setTimezone($timezone->name);
        $end = $period->endsAt($start);

        AggregateVersion::advance($subscription, $subscription->version);
        $subscription->update(['paid_period_start' => $start, 'paid_period_end' => $end]);
        $context->record(PeriodPaid::class, $subscription->id, [
            'gateway' => $this->gateway,
            'billing_period' => $period->name(),
            'amount' => $this->amount,
            'period_start' => (string) $timezone->localDate($start),
            'period_end' => (string) $timezone->localDate($end),
            'version' => $subscription->version,
        ]);

        return ['version' => $subscription->version, 'paid_period_start' => $start->toIso8601String(), 'paid_period_end' => $end->toIso8601String()];
    }
}
