<?php

namespace App\Domain\Assistant\Modes\Watcher;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\Context\Dossier\DossierAgreements;
use App\Domain\Assistant\Context\Dossier\DossierDecisions;
use App\Domain\Assistant\Context\Dossier\Observations\AnsweredCustomerQuestions\AnsweredCustomerQuestions;
use App\Domain\Assistant\Context\Dossier\Observations\AnsweredPaymentQuestions\AnsweredPaymentQuestions;
use App\Domain\Assistant\Context\Dossier\Observations\AppointmentChanges\AppointmentChanges;
use App\Domain\Assistant\Context\Dossier\Observations\ApprovedInRow\ApprovedInRow;
use App\Domain\Assistant\Context\Dossier\Observations\CardResults\CardResults;
use App\Domain\Assistant\Context\Dossier\Observations\DeclinedOffers\DeclinedOffers;
use App\Domain\Assistant\Context\Dossier\Observations\JobBriefEdits\JobBriefEdits;
use App\Domain\Assistant\Context\Dossier\Observations\Observations;
use App\Domain\Assistant\Context\Dossier\Observations\QuoteChanges\QuoteChanges;
use App\Domain\Assistant\Context\Dossier\Observations\SaidPrices\SaidPrices;
use App\Domain\Assistant\Context\Dossier\OpenItems\Access\MissingAccessItems;
use App\Domain\Assistant\Context\Dossier\OpenItems\Appointments\AppointmentItems;
use App\Domain\Assistant\Context\Dossier\OpenItems\Appointments\EndedVisitItems;
use App\Domain\Assistant\Context\Dossier\OpenItems\Calendar\AbsenceHappenings;
use App\Domain\Assistant\Context\Dossier\OpenItems\Calendar\AbsenceItems;
use App\Domain\Assistant\Context\Dossier\OpenItems\Company\CompanyAppointmentItems;
use App\Domain\Assistant\Context\Dossier\OpenItems\Company\CompanyJobItems;
use App\Domain\Assistant\Context\Dossier\OpenItems\Company\DecisionsSinceBriefing;
use App\Domain\Assistant\Context\Dossier\OpenItems\Company\DoneToday;
use App\Domain\Assistant\Context\Dossier\OpenItems\Company\UnansweredVisitQuestions;
use App\Domain\Assistant\Context\Dossier\OpenItems\Costs\UndecidedReceiptItems;
use App\Domain\Assistant\Context\Dossier\OpenItems\Costs\UndocumentedCostItems;
use App\Domain\Assistant\Context\Dossier\OpenItems\Documents\DocumentItems;
use App\Domain\Assistant\Context\Dossier\OpenItems\Jobs\FinishedJobItems;
use App\Domain\Assistant\Context\Dossier\OpenItems\Notebook\NotebookItems;
use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItems;
use App\Domain\Assistant\Context\Dossier\OpenItems\Proposals\ProposalItems;
use App\Domain\Assistant\Context\Dossier\OpenItems\Quotes\QuoteItems;
use App\Domain\Assistant\Context\Dossier\OpenItems\Resends\ResendItems;
use App\Domain\Assistant\Context\Dossier\OpenItems\Undelivered\UndeliveredItems;
use App\Domain\Assistant\Context\Dossier\Subjects\Company\CompanyDossier;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubjects;
use App\Domain\Assistant\Context\Dossier\Subjects\Job\JobDossier;
use App\Domain\Assistant\Context\Dossier\Subjects\Room\RoomDossier;
use App\Domain\Assistant\Modes\Watcher\Cards\DailyCardCap;
use App\Domain\Assistant\Modes\Watcher\Cues\AbsenceReturn\AbsenceReturnCues;
use App\Domain\Assistant\Modes\Watcher\Cues\CollisionRetries\CollisionRetries;
use App\Domain\Assistant\Modes\Watcher\Cues\CuesCommand;
use App\Domain\Assistant\Modes\Watcher\Cues\CueTrigger;
use App\Domain\Assistant\Modes\Watcher\Cues\Events\CueRecorded;
use App\Domain\Assistant\Modes\Watcher\Cues\Events\CueUpdated;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\AbsenceReturn\AbsenceReturnGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\ClosedSubject\ClosedSubjectGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CollisionRetry\CollisionRetryGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CompanyDailyCap\CompanyDailyCapGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuards;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CustomerStep\CustomerStepGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\EveningBriefing\EveningBriefingGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\FollowUpPending\FollowUpPendingGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\MissedBriefing\MissedBriefingGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\Night\NightGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\PackOffer\PackOfferGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\ReducedMode\ReducedModeGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\SoftCapBatch\SoftCapBatchGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\SpendingCap\SpendingCapGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\SubjectDailyCap\SubjectDailyCapGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\UnsentAnswer\UnsentAnswerGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\InvoiceOverdue\InvoiceOverdueCues;
use App\Domain\Assistant\Modes\Watcher\Cues\PackOffer\DuePackOffers;
use App\Domain\Assistant\Modes\Watcher\Cues\PackOffer\PackOfferCues;
use App\Domain\Assistant\Modes\Watcher\Cues\Skipped\SkippedCueCovers;
use App\Domain\Assistant\Modes\Watcher\Decisions\Events\DecisionRecorded;
use App\Domain\Assistant\Modes\Watcher\Decisions\Log\StoredThinkingLog;
use App\Domain\Assistant\Modes\Watcher\Decisions\Silence\SilenceCommand;
use App\Domain\Assistant\Modes\Watcher\Decisions\StoredDossierDecisions;
use App\Domain\Assistant\Modes\Watcher\PersonErasure\ThinkingErasureStep;
use App\Domain\Assistant\Modes\Watcher\Resends\UnjudgedResendNotice;
use App\Domain\Assistant\Rejections\DisableRejectedAgreement;
use App\Domain\Assistant\Rejections\RememberRejectedKind;
use App\Domain\Assistant\Thinking\ThinkingLog;
use App\Domain\Assistant\Tools\ProposeCollisionResolution\ProposeCollisionResolutionTool;
use App\Domain\Assistant\Tools\ProposeCollisionResolution\Sides\CollisionSide;
use App\Domain\Assistant\Tools\ProposeCollisionResolution\Sides\CollisionSides;
use App\Domain\Assistant\Tools\ProposeCollisionResolution\Sides\Held\HeldSide;
use App\Domain\Assistant\Tools\ProposeCollisionResolution\Sides\Offered\OfferedSide;
use App\Domain\Assistant\Tools\ResendJudgment\Resend\ResendMessageTool;
use App\Domain\Assistant\Tools\ResendJudgment\Withdraw\WithdrawMessageTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\TemplateDraft;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\Exports\DuePackOffer;
use App\Domain\Exports\PackOffers;
use App\Domain\People\PeopleServiceProvider;
use App\Domain\Proposals\CitedAgreements;
use App\Domain\Proposals\Commands\CustomerReply\Contents\Template\ApprovedTemplates;
use App\Domain\Proposals\Commands\SendAccountantPack\PackOffer;
use App\Domain\Proposals\TurnCardCap;
use Illuminate\Support\ServiceProvider;

/**
 * Hlídač mimo samotný režim ({@see WatcherMode} registruje modul tahu): podněty a jejich spouštěč
 * (#222), stráže podnětů (#223), složka myslícího tahu (subjekty, zdroje otevřených věcí a postřehů), rozhodnutí ve složce
 * a jejich události a příkazy `cues` a `silence` (metrika mlčení, #1138), úsudek nad „Poslat znovu?“ (#199): nástroje,
 * část složky a oznámení řemeslníkovi, když tah nad ním mlčel, a ověření schválené karty se zprávou ze šablony
 * z myšlení (#227).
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

    /** Zdroje postřehů složky (`ObservationSource`, #1216). */
    public const string OBSERVATIONS = 'assistant.observations';

    public function register(): void
    {
        $this->app->when(CueTrigger::class)->needs('$preparations')->giveTagged(self::CUE_PREPARATIONS);
        $this->app->when(SkippedCueCovers::class)->needs('$covers')->giveTagged(EventsServiceProvider::SKIPPED_CUE_COVERS);
        // Třikrát zahozený druh návrhu k zákazníkovi se zapamatuje (#228) dřív, než spouštěč podnětů probudí myslící tah.
        // Opačný směr: dohoda, podle které řemeslník třikrát za sebou zahodil krok, se sama vypne (#1219).
        $this->app->tag([RememberRejectedKind::class, DisableRejectedAgreement::class], self::CUE_PREPARATIONS);
        // Pořadí je pořadí dotazu ({@see CueGuards::admit()}, první verdikt vyhrává). `NightGuard` je první: v noci
        // jiná stráž rozhoduje jen o podnětu z činu, který řemeslník právě udělal (karta #2480, úkon v aplikaci #2497), takže ani kód po jejím verdiktu mu sám od sebe nic nepošle (#2472). `CollisionRetryGuard` hned po ní: závěrečná
        // kontrola srážky musí skončit `collision_unresolved` (oznámení řemeslníkovi) dřív, než ji úsporný režim zahodí
        // nebo strop sloučí do porady (#352, review #1345, S2; hlídá `CollisionRetriesTest`).
        // `PackOfferGuard` také před úsporným režimem a stropy: model nevolá (#2442).
        // `FollowUpPendingGuard` až za stropy, těsně před `CustomerStepGuard`: podnět po předané odpovědi počká na navazující tah
        // (#1218), ale stropy ho posoudí dřív. Jeho odklad zapíše `batched_at`, a před stropy by je obešel (review #1375 k2, S1).
        // Totéž platí pro `UnsentAnswerGuard` (#1819).
        $this->app->tag([NightGuard::class, CollisionRetryGuard::class, PackOfferGuard::class, AbsenceReturnGuard::class, ClosedSubjectGuard::class, ReducedModeGuard::class, MissedBriefingGuard::class, EveningBriefingGuard::class, SpendingCapGuard::class, SoftCapBatchGuard::class, CompanyDailyCapGuard::class, SubjectDailyCapGuard::class, FollowUpPendingGuard::class, UnsentAnswerGuard::class, CustomerStepGuard::class], self::CUE_GUARDS);
        CueGuards::bind($this->app, self::CUE_GUARDS);
        // Složka myslícího tahu: subjekty a zdroje otevřených věcí; konstanty registrů zůstávají u modulu tahu.
        $this->app->tag([RoomDossier::class, JobDossier::class, CompanyDossier::class], AssistantServiceProvider::DOSSIER_SUBJECTS);
        $this->app->tag([AppointmentItems::class, EndedVisitItems::class, ProposalItems::class, ResendItems::class, UndeliveredItems::class, CompanyJobItems::class, CompanyAppointmentItems::class, DecisionsSinceBriefing::class, DoneToday::class, AbsenceItems::class, AbsenceHappenings::class, UnansweredVisitQuestions::class, DocumentItems::class, QuoteItems::class, FinishedJobItems::class, NotebookItems::class, MissingAccessItems::class, UndocumentedCostItems::class, UndecidedReceiptItems::class], AssistantServiceProvider::OPEN_ITEMS);
        DossierSubjects::bind($this->app, AssistantServiceProvider::DOSSIER_SUBJECTS);
        OpenItems::bind($this->app, AssistantServiceProvider::OPEN_ITEMS);
        $this->app->tag([CardResults::class, ApprovedInRow::class, AnsweredCustomerQuestions::class, AnsweredPaymentQuestions::class, AppointmentChanges::class, JobBriefEdits::class, QuoteChanges::class, DeclinedOffers::class, SaidPrices::class], self::OBSERVATIONS);
        Observations::bind($this->app, self::OBSERVATIONS);
        $this->app->bind(DossierDecisions::class, StoredDossierDecisions::class);
        // Deník: proč se Bára ozvala a neozvala (#197).
        $this->app->bind(ThinkingLog::class, StoredThinkingLog::class);
        $this->app->bind(TurnCardCap::class, DailyCardCap::class);
        // Odkaz kroku na dohodu (#1219): jen dohoda, kterou Bára k subjektu karty dostává ve složce.
        $this->app->bind(CitedAgreements::class, DossierAgreements::class);
        $this->app->tag([ResendMessageTool::class, WithdrawMessageTool::class, ProposeCollisionResolutionTool::class], AssistantServiceProvider::TOOLS);
        $this->app->tag([HeldSide::class, OfferedSide::class], self::COLLISION_SIDES);
        CollisionSides::bind($this->app, self::COLLISION_SIDES);
        // Schválená karta se šablonou z myšlení skládá zprávu stejně jako nástroj (#227).
        $this->app->bind(ApprovedTemplates::class, TemplateDraft::class);

        // Balík pro účetní, který vznikl sám, se nabídne první pracovní den ráno (#2442).
        $this->app->bind(PackOffers::class, PackOfferCues::class);
        $this->app->bind(DuePackOffer::class, PackOffer::class);

        $this->app->tag([UnjudgedResendNotice::class, CueTrigger::class, CollisionRetries::class, InvoiceOverdueCues::class, AbsenceReturnCues::class, DuePackOffers::class, SkippedCueCovers::class], EventsServiceProvider::CONSUMERS);
        $this->app->tag([CueRecorded::class, CueUpdated::class, DecisionRecorded::class], EventsServiceProvider::TYPES);
        $this->app->tag([ThinkingErasureStep::class], PeopleServiceProvider::ERASURE_STEPS);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([CuesCommand::class, SilenceCommand::class]);
        }
    }
}
