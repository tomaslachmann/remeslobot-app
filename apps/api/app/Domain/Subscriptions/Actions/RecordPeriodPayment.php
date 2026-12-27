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
use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use App\Domain\Company\ReducedMode\ReducedModeReasons;
use App\Domain\SpendingCap\Cap\SpendingCap;
use App\Domain\SpendingCap\Cap\SpendingCapState;
use App\Domain\Subscriptions\Arrears\Arrears;
use App\Domain\Subscriptions\Arrears\ArrearsNotices;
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
 * `minutes_month_start`.
 *
 * Platba novější než neprošlá platba ukončí její lhůty, starší jen když prodlouží zaplacené období; firmu, kterou kvůli ní převedl do úsporného režimu
 * {@see RestrictUnpaid}, vrátí mezi platící, když ji tam nedrží i jiný důvod (#320). Ostatní důvody z předplatného
 * (konec zkušebního období, #316) ukončí kterákoli platba. Jiný stav firmy nemění: zkušební firma zůstane zkušební a tvrdý strop útraty platí dál.
 * Jestli má Bára po platbě něco říct, řekne `announce`: jen když o tom, co platba ukončila, předtím mluvila (#320, #2501).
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

        $company = Company::current();
        $timezone = $company->timezone;
        $paidAt = CarbonImmutable::parse($this->paidAt);
        if ($this->amount !== PriceWithVat::of($period->price(PaymentSettings::monthlyPrice()), $timezone->localDate($paidAt))) {
            throw new Rejection('payment_amount_mismatch', 'Zaplacená částka neodpovídá ceně období.');
        }

        $runningUntil = $subscription->paid_period_end?->greaterThan($paidAt) === true ? $subscription->paid_period_end : null;
        $start = ($runningUntil ?? $paidAt)->setTimezone($timezone->name);
        $end = $period->endsAt($start);

        AggregateVersion::advance($subscription, $subscription->version);
        $subscription->fill([
            'paid_period_start' => $runningUntil === null ? $start : $subscription->paid_period_start,
            'paid_period_end' => $end,
            'last_paid_at' => $paidAt->max($subscription->last_paid_at ?? $paidAt),
        ]);
        // Co platba ukončí, Bára už ohlásila: neprošlou platbu, nebo úsporný režim z předplatného; bez věty do něj firma s aktivním členem nepřejde.
        $reasons = app(ReducedModeReasons::class);
        $told = $subscription->arrears_notified_at !== null || $reasons->subscriptionReasonsOf($company) !== [];
        $cleared = $this->clearArrears($subscription, $paidAt);
        $subscription->save();
        $context->record(PeriodPaid::class, $subscription->id, [
            'gateway' => $this->gateway,
            'billing_period' => $period->name(),
            'amount' => $this->amount,
            'currency' => $this->currency,
            'period_start' => (string) $timezone->localDate($start),
            'period_end' => (string) $timezone->localDate($end),
            'version' => $subscription->version,
        ]);

        // Vrácená je jen firma, kterou v úsporném režimu nedrží jiný důvod (účet ke smazání).
        $ended = array_diff($reasons->fromSubscription(), $cleared ? [] : [ArrearsNotices::REASON]);
        $left = array_map(fn (string $reason): array => SwitchReducedMode::leave($reason, to: CompanyMode::Active)->handle($context), $ended);
        $restored = array_any($left, fn (array $result): bool => $result['switched'] === true && $result['mode'] !== CompanyMode::Reduced->value);

        // Jestli po platbě říct větu, se rozhodne jednou tady: opakovaný webhook to podle pozdějšího stavu nezmění.
        $announce = $told && $cleared && ($restored || app(SpendingCap::class)->state($company->id) === SpendingCapState::Hard);

        return ['restored' => $restored, 'announce' => $announce, 'version' => $subscription->version, 'period_start' => $start->toIso8601String(), 'paid_period_end' => $end->toIso8601String()];
    }

    /**
     * Ukončí běžící lhůty, když pro ně po platbě není důvod. Platba starší než neprošlá platba, jejíž webhook přišel až
     * po ní, za ni nezaplatila: jen když prodloužila zaplacené období, začne nezaplacení znovu až po jeho konci.
     */
    private function clearArrears(Subscription $subscription, CarbonImmutable $paidAt): bool
    {
        $unpaid = $subscription->unpaid_since;
        if ($unpaid === null || $subscription->payment_failed_at?->greaterThan($paidAt) !== true) {
            $subscription->fill(['payment_failed_at' => null, 'unpaid_since' => null, 'arrears_notified_at' => null]);

            return true;
        }
        $since = Arrears::unpaidSince($subscription, $unpaid);
        if ($since->equalTo($unpaid)) {
            return false;
        }
        $subscription->fill(['unpaid_since' => $since, 'arrears_notified_at' => null]);

        return true;
    }
}
