<?php

namespace App\Domain\Assistant\Modes\Watcher;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\Context\Dossier\DossierDecisions;
use App\Domain\Assistant\Context\Dossier\OpenItems\Appointments\AppointmentItems;
use App\Domain\Assistant\Context\Dossier\OpenItems\Company\CompanyAppointmentItems;
use App\Domain\Assistant\Context\Dossier\OpenItems\Company\CompanyJobItems;
use App\Domain\Assistant\Context\Dossier\OpenItems\Company\DecisionsSinceBriefing;
use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItems;
use App\Domain\Assistant\Context\Dossier\OpenItems\Proposals\ProposalItems;
use App\Domain\Assistant\Context\Dossier\OpenItems\Resends\ResendItems;
use App\Domain\Assistant\Context\Dossier\Subjects\Company\CompanyDossier;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubjects;
use App\Domain\Assistant\Context\Dossier\Subjects\Job\JobDossier;
use App\Domain\Assistant\Context\Dossier\Subjects\Room\RoomDossier;
use App\Domain\Assistant\Modes\Watcher\Cues\CollisionRetries\CollisionRetries;
use App\Domain\Assistant\Modes\Watcher\Cues\CuesCommand;
use App\Domain\Assistant\Modes\Watcher\Cues\CueTrigger;
use App\Domain\Assistant\Modes\Watcher\Cues\Events\CueRecorded;
use App\Domain\Assistant\Modes\Watcher\Cues\Events\CueUpdated;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\ClosedSubject\ClosedSubjectGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CollisionRetry\CollisionRetryGuard;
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
use App\Domain\Assistant\Tools\ProposeCollisionResolution\ProposeCollisionResolutionTool;
use App\Domain\Assistant\Tools\ProposeCollisionResolution\Sides\CollisionSide;
use App\Domain\Assistant\Tools\ProposeCollisionResolution\Sides\CollisionSides;
use App\Domain\Assistant\Tools\ProposeCollisionResolution\Sides\Held\HeldSide;
use App\Domain\Assistant\Tools\ProposeCollisionResolution\Sides\Offered\OfferedSide;
use App\Domain\Assistant\Tools\ResendJudgment\Resend\ResendMessageTool;
use App\Domain\Assistant\Tools\ResendJudgment\Withdraw\WithdrawMessageTool;
use App\Domain\Events\EventsServiceProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Hlídač mimo samotný režim ({@see WatcherMode} registruje modul tahu): podněty a jejich spouštěč
 * (#222), stráže podnětů (#223), složka myslícího tahu (subjekty a zdroje otevřených věcí), rozhodnutí ve složce
 * a jejich události a příkazy `cues` a `silence` (metrika mlčení, #1138) a úsudek nad „Poslat znovu?“ (#199): nástroje,
 * část složky a oznámení řemeslníkovi, když tah nad ním mlčel.
 * Registruje se po modulu tahu parťáka, spouštěč podnětů tak zůstává posledním konzumentem tahu.
 */
final class WatcherServiceProvider extends ServiceProvider
{
    /** Stráže podnětů ({@see CueGuard}); pořadí registrace je pořadí, ve kterém se ptají. */
    public const string CUE_GUARDS = 'assistant.cue_guards';

    /** Přípravy složky před probuzením tahu (`PreparesCue`). */
    public const string CUE_PREPARATIONS = 'assistant.cue_preparations';

    /** Strany srážky podle stavu termínu pro návrh řešení srážky ({@see CollisionSide}, #352). */
    public const string COLLISION_SIDES = 'assistant.collision_sides';

    public function register(): void
    {
        $this->app->when(CueTrigger::class)->needs('$preparations')->giveTagged(self::CUE_PREPARATIONS);
        // Pořadí je pořadí dotazu ({@see CueGuards::admit()}, první verdikt vyhrává). `CollisionRetryGuard` je první: závěrečná
        // kontrola srážky musí skončit `collision_unresolved` (oznámení řemeslníkovi) dřív, než ji úsporný režim zahodí
        // nebo strop sloučí do porady (#352, review #1345, S2; hlídá `CollisionRetriesTest`).
        $this->app->tag([CollisionRetryGuard::class, ClosedSubjectGuard::class, ReducedModeGuard::class, MissedBriefingGuard::class, EveningBriefingGuard::class, SpendingCapGuard::class, SoftCapBatchGuard::class, CompanyDailyCapGuard::class, SubjectDailyCapGuard::class, CustomerStepGuard::class], self::CUE_GUARDS);
        CueGuards::bind($this->app, self::CUE_GUARDS);
        // Složka myslícího tahu: subjekty a zdroje otevřených věcí; konstanty registrů zůstávají u modulu tahu.
        $this->app->tag([RoomDossier::class, JobDossier::class, CompanyDossier::class], AssistantServiceProvider::DOSSIER_SUBJECTS);
        $this->app->tag([AppointmentItems::class, ProposalItems::class, ResendItems::class, CompanyJobItems::class, CompanyAppointmentItems::class, DecisionsSinceBriefing::class], AssistantServiceProvider::OPEN_ITEMS);
        DossierSubjects::bind($this->app, AssistantServiceProvider::DOSSIER_SUBJECTS);
        OpenItems::bind($this->app, AssistantServiceProvider::OPEN_ITEMS);
        $this->app->bind(DossierDecisions::class, StoredDossierDecisions::class);
        $this->app->tag([ResendMessageTool::class, WithdrawMessageTool::class, ProposeCollisionResolutionTool::class], AssistantServiceProvider::TOOLS);
        $this->app->tag([HeldSide::class, OfferedSide::class], self::COLLISION_SIDES);
        CollisionSides::bind($this->app, self::COLLISION_SIDES);

        $this->app->tag([UnjudgedResendNotice::class, CueTrigger::class, CollisionRetries::class], EventsServiceProvider::CONSUMERS);
        $this->app->tag([CueRecorded::class, CueUpdated::class, DecisionRecorded::class], EventsServiceProvider::TYPES);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([CuesCommand::class, SilenceCommand::class]);
        }
    }
}
