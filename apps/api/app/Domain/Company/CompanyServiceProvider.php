<?php

namespace App\Domain\Company;

use App\Domain\Actions\ActiveMembers;
use App\Domain\Ai\Spending\SpendWatch;
use App\Domain\Company\Events\CompanyCreated;
use App\Domain\Company\Events\CompanyDetailsConfirmed;
use App\Domain\Company\Events\CompanyRenamed;
use App\Domain\Company\Events\HomeBaseChanged;
use App\Domain\Company\Events\MemberAccepted;
use App\Domain\Company\Events\MemberAdded;
use App\Domain\Company\Events\PhoneRegionChanged;
use App\Domain\Company\Events\ReducedModeSwitched;
use App\Domain\Company\Events\TradeAndRegionChanged;
use App\Domain\Company\Members\CompanyActiveMembers;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Company\Persona\CompanyAssistantPersonas;
use App\Domain\Company\Phone\CompanyPhoneRegion;
use App\Domain\Company\ReducedMode\Reasons\HardCap\HardCapReason;
use App\Domain\Company\ReducedMode\Reasons\PaymentFailed\PaymentFailedReason;
use App\Domain\Company\ReducedMode\Reasons\TrialEnd\TrialEndReason;
use App\Domain\Company\ReducedMode\ReducedModeReasons;
use App\Domain\Company\ReducedMode\ReducedModeReturnCommand;
use App\Domain\Company\SpendingCaps\CompanySpendWatch;
use App\Domain\Company\SpendingCaps\SpendThresholds;
use App\Domain\Company\SpendingCaps\Thresholds\Hard\HardCapThreshold;
use App\Domain\Company\SpendingCaps\Thresholds\NearHard\NearHardCapThreshold;
use App\Domain\Company\SpendingCaps\Thresholds\Soft\SoftCapThreshold;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\People\Identifiers\Phone\PhoneRegion;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Modul firmy: registruje své typy událostí, region telefonních čísel firmy, personu parťáka
 * (do #75 z `companies`), důvody úsporného režimu s návratem po tvrdém stropu (#1118) a hranice
 * útraty s oznámením firmě po zápisu útraty (#1120).
 */
final class CompanyServiceProvider extends ServiceProvider
{
    public const string REDUCED_MODE_REASONS = 'company.reduced_mode_reasons';

    public const string SPEND_THRESHOLDS = 'company.spend_thresholds';

    public function register(): void
    {
        $this->app->bind(PhoneRegion::class, CompanyPhoneRegion::class);
        $this->app->bind(AssistantPersonas::class, CompanyAssistantPersonas::class);
        $this->app->bind(ActiveMembers::class, CompanyActiveMembers::class);

        $this->app->tag([TrialEndReason::class, HardCapReason::class, PaymentFailedReason::class], self::REDUCED_MODE_REASONS);
        ReducedModeReasons::bind($this->app, self::REDUCED_MODE_REASONS);

        $this->app->tag([SoftCapThreshold::class, NearHardCapThreshold::class, HardCapThreshold::class], self::SPEND_THRESHOLDS);
        SpendThresholds::bind($this->app, self::SPEND_THRESHOLDS);
        $this->app->bind(SpendWatch::class, CompanySpendWatch::class);

        $this->app->tag([CompanyCreated::class, CompanyRenamed::class, MemberAdded::class, MemberAccepted::class, PhoneRegionChanged::class, CompanyDetailsConfirmed::class, TradeAndRegionChanged::class, HomeBaseChanged::class, ReducedModeSwitched::class], EventsServiceProvider::TYPES);
    }

    public function boot(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            // Každou hodinu: firma se vrátí nejvýš hodinu po půlnoci prvního dne měsíce ve svém pásmu.
            $schedule->command(ReducedModeReturnCommand::class)->hourly()->onOneServer()->withoutOverlapping(10);
        });

        if ($this->app->runningInConsole()) {
            $this->commands([ReducedModeReturnCommand::class]);
        }
    }
}
