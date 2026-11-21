<?php

namespace App\Domain\Assistant\Modes\Watcher;

use App\Domain\Assistant\Context\Dossier\DossierDecisions;
use App\Domain\Assistant\Modes\Watcher\Cues\CuesCommand;
use App\Domain\Assistant\Modes\Watcher\Cues\CueTrigger;
use App\Domain\Assistant\Modes\Watcher\Cues\Events\CueRecorded;
use App\Domain\Assistant\Modes\Watcher\Cues\Events\CueUpdated;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\ClosedSubject\ClosedSubjectGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CompanyDailyCap\CompanyDailyCapGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuards;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CustomerStep\CustomerStepGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\EveningBriefing\EveningBriefingGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\MissedBriefing\MissedBriefingGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\ReducedMode\ReducedModeGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\SoftCapBatch\SoftCapBatchGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\SpendingCap\SpendingCapGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\SubjectDailyCap\SubjectDailyCapGuard;
use App\Domain\Assistant\Modes\Watcher\Decisions\Events\DecisionRecorded;
use App\Domain\Assistant\Modes\Watcher\Decisions\Silence\SilenceCommand;
use App\Domain\Assistant\Modes\Watcher\Decisions\StoredDossierDecisions;
use App\Domain\Assistant\Modes\Watcher\Resends\UnjudgedResendNotice;
use App\Domain\Events\EventsServiceProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Hlídač mimo samotný režim ({@see WatcherMode} registruje modul tahu): podněty a jejich spouštěč
 * (#222), stráže podnětů (#223), rozhodnutí ve složce a jejich události a příkazy `cues` a `silence` (metrika mlčení, #1138)
 * a oznámení řemeslníkovi, když tah nad úsudkem „Poslat znovu?“ mlčel (#199).
 * Registruje se po modulu tahu parťáka, spouštěč podnětů tak zůstává posledním konzumentem tahu.
 */
final class WatcherServiceProvider extends ServiceProvider
{
    /** Stráže podnětů ({@see CueGuard}); pořadí registrace je pořadí, ve kterém se ptají. */
    public const string CUE_GUARDS = 'assistant.cue_guards';

    /** Přípravy složky před probuzením tahu (`PreparesCue`). */
    public const string CUE_PREPARATIONS = 'assistant.cue_preparations';

    public function register(): void
    {
        $this->app->when(CueTrigger::class)->needs('$preparations')->giveTagged(self::CUE_PREPARATIONS);
        $this->app->tag([ClosedSubjectGuard::class, ReducedModeGuard::class, MissedBriefingGuard::class, EveningBriefingGuard::class, SpendingCapGuard::class, SoftCapBatchGuard::class, CompanyDailyCapGuard::class, SubjectDailyCapGuard::class, CustomerStepGuard::class], self::CUE_GUARDS);
        CueGuards::bind($this->app, self::CUE_GUARDS);
        $this->app->bind(DossierDecisions::class, StoredDossierDecisions::class);

        $this->app->tag([UnjudgedResendNotice::class, CueTrigger::class], EventsServiceProvider::CONSUMERS);
        $this->app->tag([CueRecorded::class, CueUpdated::class, DecisionRecorded::class], EventsServiceProvider::TYPES);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([CuesCommand::class, SilenceCommand::class]);
        }
    }
}
