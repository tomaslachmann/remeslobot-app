<?php

namespace App\Domain\Actions;

use App\Domain\Actions\Risk\ActionArea;
use App\Domain\Actions\Risk\ActionAreas;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirmRisk;
use App\Domain\Actions\Risk\AreaPermissions;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGrantedRisk;
use App\Domain\Actions\Risk\DefaultAreaPermissions;
use App\Domain\Actions\Risk\CustomerNever\CustomerNeverRisk;
use App\Domain\Actions\Risk\Free\FreeRisk;
use App\Domain\Actions\Risk\FreeForUser\FreeForUserRisk;
use App\Domain\Actions\Risk\RequestUntilGranted\RequestUntilGrantedRisk;
use App\Domain\Actions\Risk\RiskClass;
use App\Domain\Actions\Risk\RiskClasses;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Events\EventLog;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

final class ActionsServiceProvider extends ServiceProvider
{
    /**
     * Pevné hranice se registrují pod tímto tagem.
     */
    public const HARD_LIMITS = 'actions.hard_limits';

    /** Třídy rizika ({@see RiskClass}). */
    public const string RISK_CLASSES = 'actions.risk_classes';

    /** Oblasti akcí ({@see ActionArea}); moduly registruje modul, kterému patří (oblasti šablon v Rooms). */
    public const string ACTION_AREAS = 'actions.areas';

    public function register(): void
    {
        $this->app->tag([FreeRisk::class, FreeForUserRisk::class, ConfirmUntilGrantedRisk::class, RequestUntilGrantedRisk::class, AlwaysConfirmRisk::class, CustomerNeverRisk::class], self::RISK_CLASSES);
        RiskClasses::bind($this->app, self::RISK_CLASSES);
        ActionAreas::bind($this->app, self::ACTION_AREAS);
        // Výchozí samostatnost oblastí (#1791); TODO(#1446): dohody o samostatnosti ji přebijí.
        $this->app->bind(AreaPermissions::class, DefaultAreaPermissions::class);

        $this->app->bind(Actions::class, function (Application $app): Actions {
            /** @var iterable<HardLimit> $hardLimits */
            $hardLimits = $app->tagged(self::HARD_LIMITS);

            return new Actions($hardLimits, $app->make(SignatureVerifier::class), $app->make(EventLog::class), $app->make(RiskPolicy::class), $app->make(ActiveMembers::class));
        });
    }
}
