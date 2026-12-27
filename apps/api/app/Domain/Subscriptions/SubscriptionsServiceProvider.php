<?php

namespace App\Domain\Subscriptions;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\Subscriptions\Actions\StartSubscription;
use App\Domain\Subscriptions\Arrears\Notices\AlreadyRestricted\AlreadyRestrictedNotice;
use App\Domain\Subscriptions\Arrears\Notices\ArrearsNotice;
use App\Domain\Subscriptions\Arrears\Notices\ArrearsNoticeKinds;
use App\Domain\Subscriptions\Arrears\Notices\Capped\CappedNotice;
use App\Domain\Subscriptions\Arrears\Notices\Failed\FailedNotice;
use App\Domain\Subscriptions\Arrears\Notices\Overdue\OverdueNotice;
use App\Domain\Subscriptions\Arrears\Notices\Restored\RestoredNotice;
use App\Domain\Subscriptions\Arrears\Notices\Restricted\RestrictedNotice;
use App\Domain\Subscriptions\Arrears\Notices\TrialEnded\TrialEndedNotice;
use App\Domain\Subscriptions\Arrears\UnpaidSubscriptionsCommand;
use App\Domain\Subscriptions\Events\ArrearsNotified;
use App\Domain\Subscriptions\Events\BillingPeriodChosen;
use App\Domain\Subscriptions\Events\OverageCapChanged;
use App\Domain\Subscriptions\Events\PaymentFailed;
use App\Domain\Subscriptions\Events\PeriodPaid;
use App\Domain\Subscriptions\Events\SubscriptionStarted;
use App\Domain\Subscriptions\Gateways\Fake\FakeGateway;
use App\Domain\Subscriptions\Gateways\PaymentGateways;
use App\Domain\Subscriptions\Payments\Live\LivePayments;
use App\Domain\Subscriptions\Payments\PaymentModes;
use App\Domain\Subscriptions\Payments\PaymentSettings;
use App\Domain\Subscriptions\Payments\Pilot\PilotPayments;
use App\Domain\Subscriptions\Payments\SubscriptionPayments;
use App\Domain\Subscriptions\Periods\BillingPeriods;
use App\Domain\Subscriptions\Periods\Month\MonthlyBilling;
use App\Domain\Subscriptions\Periods\Year\YearlyBilling;
use App\Domain\Subscriptions\Plans\Assistant\AssistantPlan;
use App\Domain\Subscriptions\Plans\Plans;
use App\Domain\Subscriptions\PricePoints\BalancedPricePointDraw;
use App\Domain\Subscriptions\PricePoints\PricePointDraw;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/** Modul předplatného (#317): tarify, období platby, poskytovatelé plateb (#319), los cenového bodu a typy událostí. */
final class SubscriptionsServiceProvider extends ServiceProvider
{
    public const string PAYMENTS = 'subscriptions.payment_modes';

    public const string GATEWAYS = 'subscriptions.payment_gateways';

    public const string PLANS = 'subscriptions.plans';

    public const string BILLING_PERIODS = 'subscriptions.billing_periods';

    /** Věty o nezaplaceném předplatném a konci zkušebního období ({@see ArrearsNotice}). */
    public const string ARREARS_NOTICES = 'subscriptions.arrears_notices';

    /** Tarif a období platby nové firmy ({@see StartSubscription::forNewCompany()}): jediný tarif, měsíční platba. */
    public const string DEFAULT_PLAN = AssistantPlan::NAME;

    public const string DEFAULT_BILLING_PERIOD = MonthlyBilling::NAME;

    public function register(): void
    {
        $this->app->tag([PilotPayments::class, LivePayments::class], self::PAYMENTS);
        PaymentModes::bind($this->app, self::PAYMENTS);
        $this->app->bind(SubscriptionPayments::class, fn () => app(PaymentModes::class)->get(
            PaymentSettings::enabled() ? LivePayments::NAME : PilotPayments::NAME,
        ));

        // Poskytovatelé plateb (#319): zatím jen fake pro testy a vývoj; skutečný přibude jako další modul.
        // V produkci fake není: jeho tajemství by stačilo k předplacenému období bez platby.
        $this->app->tag($this->app->isProduction() ? [] : [FakeGateway::class], self::GATEWAYS);
        PaymentGateways::bind($this->app, self::GATEWAYS);

        $this->app->tag([AssistantPlan::class], self::PLANS);
        Plans::bind($this->app, self::PLANS);
        $this->app->tag([MonthlyBilling::class, YearlyBilling::class], self::BILLING_PERIODS);
        BillingPeriods::bind($this->app, self::BILLING_PERIODS);
        $this->app->bind(PricePointDraw::class, BalancedPricePointDraw::class);

        $this->app->tag([TrialEndedNotice::class, FailedNotice::class, OverdueNotice::class, RestrictedNotice::class, AlreadyRestrictedNotice::class, RestoredNotice::class, CappedNotice::class], self::ARREARS_NOTICES);
        ArrearsNoticeKinds::bind($this->app, self::ARREARS_NOTICES);

        $this->app->tag([SubscriptionStarted::class, BillingPeriodChosen::class, PeriodPaid::class, PaymentFailed::class, ArrearsNotified::class, OverageCapChanged::class], EventsServiceProvider::TYPES);
    }

    public function boot(): void
    {
        PaymentSettings::freeIdentity();
        if (PaymentSettings::enabled()) {
            PaymentSettings::monthlyPrice();
        }
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(UnpaidSubscriptionsCommand::class)->hourly()->onOneServer()->withoutOverlapping(10);
        });
        if ($this->app->runningInConsole()) {
            $this->commands([UnpaidSubscriptionsCommand::class]);
        }
    }
}
