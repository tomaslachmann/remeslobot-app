<?php

namespace App\Domain\Company;

use App\Domain\Actions\ActiveMembers;
use App\Domain\Company\Events\AssistantPairChosen;
use App\Domain\Company\Events\BankAccountAdded;
use App\Domain\Company\Events\BankAccountRemoved;
use App\Domain\Company\Events\CompanyCreated;
use App\Domain\Company\Events\CompanyDetailsConfirmed;
use App\Domain\Company\Events\CompanyRenamed;
use App\Domain\Company\Events\DefaultBankAccountChanged;
use App\Domain\Company\Events\HomeBaseChanged;
use App\Domain\Company\Events\MemberAccepted;
use App\Domain\Company\Events\MemberAdded;
use App\Domain\Company\Events\MemberSalutationChanged;
use App\Domain\Company\Events\PaidTrialEnded;
use App\Domain\Company\Events\PhoneRegionChanged;
use App\Domain\Company\Events\PriceBasisChanged;
use App\Domain\Company\Events\ReducedModeSwitched;
use App\Domain\Company\Events\TradeAndRegionChanged;
use App\Domain\Company\Events\TradesmanAddressChanged;
use App\Domain\Company\Members\CompanyActiveMembers;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Company\Persona\CompanyAssistantPersonas;
use App\Domain\Company\Phone\CompanyPhoneRegion;
use App\Domain\Company\ReducedMode\Reasons\AccountDeletion\AccountDeletionReason;
use App\Domain\Company\ReducedMode\Reasons\AccountDeletion\SwitchForAccountDeletion;
use App\Domain\Company\ReducedMode\Reasons\HardCap\HardCapReason;
use App\Domain\Company\ReducedMode\Reasons\PaymentFailed\PaymentFailedReason;
use App\Domain\Company\ReducedMode\Reasons\TrialEnd\EndedTrialsCommand;
use App\Domain\Company\ReducedMode\Reasons\TrialEnd\TrialEndReason;
use App\Domain\Company\ReducedMode\ReducedModeReasons;
use App\Domain\Company\ReducedMode\ReducedModeReturnCommand;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\People\Identifiers\Phone\PhoneRegion;
use App\Domain\Users\Deletion\AccountDeletionChanged;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Modul firmy: registruje své typy událostí, region telefonních čísel firmy, personu parťáka
 * (do #75 z `companies`) a důvody úsporného režimu s návratem po tvrdém stropu (#1118).
 */
final class CompanyServiceProvider extends ServiceProvider
{
    public const string REDUCED_MODE_REASONS = 'company.reduced_mode_reasons';

    public function register(): void
    {
        $this->app->bind(PhoneRegion::class, CompanyPhoneRegion::class);
        $this->app->bind(AssistantPersonas::class, CompanyAssistantPersonas::class);
        $this->app->bind(ActiveMembers::class, CompanyActiveMembers::class);

        $this->app->tag([TrialEndReason::class, HardCapReason::class, PaymentFailedReason::class, AccountDeletionReason::class], self::REDUCED_MODE_REASONS);
        ReducedModeReasons::bind($this->app, self::REDUCED_MODE_REASONS);

        $this->app->tag([CompanyCreated::class, CompanyRenamed::class, MemberAdded::class, MemberAccepted::class, PhoneRegionChanged::class, CompanyDetailsConfirmed::class, TradeAndRegionChanged::class, AssistantPairChosen::class, HomeBaseChanged::class, TradesmanAddressChanged::class, MemberSalutationChanged::class, ReducedModeSwitched::class, PaidTrialEnded::class, BankAccountAdded::class, BankAccountRemoved::class, DefaultBankAccountChanged::class, PriceBasisChanged::class], EventsServiceProvider::TYPES);
    }

    public function boot(): void
    {
        // Účet je uživatele, ne firmy, proto mimo log událostí (#323).
        Event::listen(AccountDeletionChanged::class, SwitchForAccountDeletion::class);
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            // Každou hodinu: firma se vrátí nejvýš hodinu po půlnoci prvního dne měsíce ve svém pásmu.
            $schedule->command(ReducedModeReturnCommand::class)->hourly()->onOneServer()->withoutOverlapping(10);
            $schedule->command(EndedTrialsCommand::class)->hourly()->onOneServer()->withoutOverlapping(10);
        });

        if ($this->app->runningInConsole()) {
            $this->commands([ReducedModeReturnCommand::class, EndedTrialsCommand::class]);
        }
    }
}
