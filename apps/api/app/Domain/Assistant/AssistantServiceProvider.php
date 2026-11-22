<?php

namespace App\Domain\Assistant;

use App\Domain\Assistant\ClaimChecks\Kinds\CheckKind;
use App\Domain\Assistant\ClaimChecks\Kinds\CheckKinds;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\CustomerReply\CustomerReplyCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\DictatedMessage\DictatedMessageCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\SearchAnswer\SearchAnswerCheck;
use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItemSource;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Assistant\Context\HeldMemoryRecall;
use App\Domain\Assistant\Context\MemoryRecall;
use App\Domain\Assistant\Decisions\Execute\ExecuteDecision;
use App\Domain\Assistant\Decisions\ExecuteAndNotify\ExecuteAndNotifyDecision;
use App\Domain\Assistant\Decisions\GateDecision;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Decisions\Reject\RejectDecision;
use App\Domain\Assistant\Fallbacks\DailyTurnCap\DailyTurnCapFallback;
use App\Domain\Assistant\Fallbacks\InputsGone\InputsGoneFallback;
use App\Domain\Assistant\Fallbacks\NoCustomerReply\NoCustomerReplyFallback;
use App\Domain\Assistant\Fallbacks\NoDecision\NoDecisionFallback;
use App\Domain\Assistant\Fallbacks\NotStarted\NotStartedFallback;
use App\Domain\Assistant\Fallbacks\OverDailyTurnCap\OverDailyTurnCapFallback;
use App\Domain\Assistant\Fallbacks\OverReducedMode\OverReducedModeFallback;
use App\Domain\Assistant\Fallbacks\ReducedMode\ReducedModeFallback;
use App\Domain\Assistant\Fallbacks\ResumeLimit\ResumeLimitFallback;
use App\Domain\Assistant\Fallbacks\RetriesExhausted\RetriesExhaustedFallback;
use App\Domain\Assistant\Fallbacks\RetryLimit\RetryLimitFallback;
use App\Domain\Assistant\Fallbacks\ToolLimit\ToolLimitFallback;
use App\Domain\Assistant\Fallbacks\TurnBudget\TurnBudgetFallback;
use App\Domain\Assistant\Fallbacks\TurnFallback;
use App\Domain\Assistant\Fallbacks\TurnFallbacks;
use App\Domain\Assistant\Fallbacks\UnrecoverableRecord\UnrecoverableRecordFallback;
use App\Domain\Assistant\FollowUp\LeftWaiting\CustomerLeftWaiting;
use App\Domain\Assistant\FollowUp\LeftWaiting\PrincipalWillReplyTemplate;
use App\Domain\Assistant\Gate\Charset\CharsetStep;
use App\Domain\Assistant\Gate\Claims\ClaimsStep;
use App\Domain\Assistant\Gate\CustomerScope\CustomerScopeStep;
use App\Domain\Assistant\Gate\GateStep;
use App\Domain\Assistant\Gate\GateSteps;
use App\Domain\Assistant\Gate\ModeAllowlist\ModeAllowlistStep;
use App\Domain\Assistant\Gate\RiskClass\RiskClassStep;
use App\Domain\Assistant\Gate\SilentCustomer\SilentCustomerStep;
use App\Domain\Assistant\Gate\SilentCustomer\SilentModeQuestion;
use App\Domain\Assistant\Gate\Source\SourceStep;
use App\Domain\Assistant\Gate\Table\GateTable;
use App\Domain\Assistant\Gate\ToolGate;
use App\Domain\Assistant\Gate\ToolInput\ToolInputStep;
use App\Domain\Assistant\Modes\Customer\CustomerMode;
use App\Domain\Assistant\Modes\Dictation\DictationMode;
use App\Domain\Assistant\Modes\DrawerSearch\DrawerSearchMode;
use App\Domain\Assistant\Modes\Origins\ModeTurnOrigins;
use App\Domain\Assistant\Modes\Tradesman\Changes\ChangeSentenceModel;
use App\Domain\Assistant\Modes\Tradesman\Changes\ChangeSentenceTrigger;
use App\Domain\Assistant\Modes\Tradesman\Changes\TurnChangeSentence;
use App\Domain\Assistant\Modes\Tradesman\Summaries\ConversationSummaryTrigger;
use App\Domain\Assistant\Modes\Tradesman\TradesmanMode;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Modes\Watcher\WatcherMode;
use App\Domain\Assistant\Modes\Watcher\WatcherServiceProvider;
use App\Domain\Assistant\Rejections\RememberRejectedKind;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Replies\ReceiptConfirmationTemplate;
use App\Domain\Assistant\Replies\ReplyPendingTemplate;
use App\Domain\Assistant\Script\CompanyScript;
use App\Domain\Assistant\Script\Script;
use App\Domain\Assistant\Skips\DailyTurnCap\DailyTurnCap;
use App\Domain\Assistant\Skips\ReducedMode\ReducedModeSkip;
use App\Domain\Assistant\Skips\TurnSkip;
use App\Domain\Assistant\Skips\TurnSkips;
use App\Domain\Assistant\Sources\Cue\CueSource;
use App\Domain\Assistant\Sources\FollowUp\FollowUpSource;
use App\Domain\Assistant\Sources\Subject\SubjectSource;
use App\Domain\Assistant\Sources\TurnSource;
use App\Domain\Assistant\Sources\TurnSources;
use App\Domain\Assistant\Starts\Cue\CueStart;
use App\Domain\Assistant\Starts\Message\MessageStart;
use App\Domain\Assistant\Starts\TurnStart;
use App\Domain\Assistant\Starts\TurnStarts;
use App\Domain\Assistant\Subjects\Company\CompanyTurnSubject;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnTrigger;
use App\Domain\Assistant\Subjects\DrawerSearch\DrawerSearchTurnSubject;
use App\Domain\Assistant\Subjects\Job\JobTurnSubject;
use App\Domain\Assistant\Subjects\Job\NoOpenJobDocuments;
use App\Domain\Assistant\Subjects\Job\OpenJobDocuments;
use App\Domain\Assistant\Subjects\Room\FollowUp\FollowUpTrigger;
use App\Domain\Assistant\Subjects\Room\MootCards\WithdrawMootCards;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Subjects\Room\RoomTurnTrigger;
use App\Domain\Assistant\Subjects\Room\RoomUnassignmentSettlement;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\AlternativeSlots\AlternativeSlotsTool;
use App\Domain\Assistant\Tools\AnswerSearch\AnswerSearchTool;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\CloseHandoff\CloseHandoffTool;
use App\Domain\Assistant\Tools\ConfirmOfferedTime\ConfirmOfferedTimeTool;
use App\Domain\Assistant\Tools\DaySchedule\DayScheduleTool;
use App\Domain\Assistant\Tools\DraftCustomerMessage\DraftCustomerMessageTool;
use App\Domain\Assistant\Tools\EnquiryBrief\Customer\UpdateEnquiryBriefTool;
use App\Domain\Assistant\Tools\EnquiryBrief\Tradesman\UpdateJobBriefTool;
use App\Domain\Assistant\Tools\ForgetMemory\ForgetMemoryTool;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Assistant\Tools\FreeTime\FreeTimeTool;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\GetTotal\GetTotalTool;
use App\Domain\Assistant\Tools\HoldAppointment\HoldAppointmentTool;
use App\Domain\Assistant\Tools\JobStatus\JobStatusTool;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\MonthSchedule\MonthScheduleTool;
use App\Domain\Assistant\Tools\NamePerson\NamePersonTool;
use App\Domain\Assistant\Tools\NoteFromCustomer\NoteFromCustomerTool;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use App\Domain\Assistant\Tools\OpenEnquiry\OpenEnquiryTool;
use App\Domain\Assistant\Tools\OpenJobs\OpenJobsTool;
use App\Domain\Assistant\Tools\PersonContact\PersonContactTool;
use App\Domain\Assistant\Tools\ProposeRoomAssignment\ProposeRoomAssignmentTool;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Assistant\Tools\RefuseContact\RefuseContactTool;
use App\Domain\Assistant\Tools\Remember\RememberTool;
use App\Domain\Assistant\Tools\Remember\Subjects\Job\JobSubject;
use App\Domain\Assistant\Tools\Remember\Subjects\None\NoSubject;
use App\Domain\Assistant\Tools\Remember\Subjects\Person\PersonSubject;
use App\Domain\Assistant\Tools\Remember\Subjects\RememberSubject;
use App\Domain\Assistant\Tools\Remember\Subjects\RememberSubjects;
use App\Domain\Assistant\Tools\Remember\Subjects\Tradesman\TradesmanSubject;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\AcceptedTime\AcceptedTimeClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Agreement\AgreementClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Appointment\AppointmentClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\CorrectsMessage\CorrectsMessageClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\DatedTopic\DatedTopicClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\FreeWindow\FreeWindowClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\HandoffClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Info\InfoClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Price\PriceClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\PublicProfile\PublicProfileClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\RelayedDiscount\RelayedDiscountClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\RelayedTerms\RelayedTermsClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Slot\SlotClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\TradesmanSaid\TradesmanSaidClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\RevisitAt\RevisitAtTool;
use App\Domain\Assistant\Tools\SaveCustomerContact\SaveCustomerContactTool;
use App\Domain\Assistant\Tools\SaveJobAddress\SaveJobAddressTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ApologyNoSlots\ApologyNoSlotsOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ApologyTwoSlots\ApologyTwoSlotsOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\AppointmentConfirmed\AppointmentConfirmedOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ConfirmReminder\ConfirmReminderOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ReceiptConfirmation\ReceiptConfirmationOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\StillConfirming\StillConfirmingOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffers;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TomorrowConfirm\TomorrowConfirmOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Assistant\Tools\SkipCustomerReply\SkipCustomerReplyTool;
use App\Domain\Assistant\Tools\StaySilent\StaySilentTool;
use App\Domain\Assistant\Tools\SuggestOtherTime\SuggestOtherTimeTool;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\Tools\Visits\VisitsTool;
use App\Domain\Assistant\Tools\WakeSubject\WakeSubjectTool;
use App\Domain\Assistant\Tools\WeekSchedule\WeekScheduleTool;
use App\Domain\Assistant\Tools\WithdrawHeldTime\WithdrawHeldTimeTool;
use App\Domain\Assistant\Tools\WithdrawProposal\Watcher\WithdrawOwnProposalTool;
use App\Domain\Assistant\Tools\WithdrawProposal\WithdrawProposalTool;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Conversation\Changes\ChangeSentence;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\Proposals\Commands\CustomerReply\ApprovedClaims;
use App\Domain\Proposals\TurnOrigins;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\RoomsServiceProvider;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Modul tahu parťáka (#29): režimy, subjekty, nástroje, kroky a rozhodnutí brány a důvody zálohy
 * jako moduly v registrech, spouštěče tahů z příchozích zpráv místnosti, ze zpráv řemeslníka
 * v rozhovoru (#219), věta o změnách z tahu `tradesman` (#461) a dočasné vrstvy kontextu, které nahradí #28
 * (scénář) a #69 (paměť). Podněty, stráže a rozhodnutí Hlídače registruje {@see WatcherServiceProvider}.
 */
final class AssistantServiceProvider extends ServiceProvider
{
    /** Režimy tahu ({@see TurnMode}). */
    public const string MODES = 'assistant.modes';

    /** Subjekty tahu ({@see TurnSubject}). */
    public const string SUBJECTS = 'assistant.subjects';

    /** Zdroje tahu podle podnětu ({@see TurnSource}). */
    public const string SOURCES = 'assistant.sources';

    /** Starty tahu podle podnětu ({@see TurnStart}). */
    public const string STARTS = 'assistant.starts';

    /** Nástroje parťáka ({@see TurnTool}); katalog v1 přinese #104. */
    public const string TOOLS = 'assistant.tools';

    /** Subjekty paměti nástroje `remember` ({@see RememberSubject}). */
    public const string REMEMBER_SUBJECTS = 'assistant.remember_subjects';

    /** Druhy tvrzení v `reply_customer` ({@see ClaimKind}). */
    public const string CLAIM_KINDS = 'assistant.claim_kinds';

    /** Šablony, které smí poslat myšlení ({@see TemplateOffer}, #227). */
    public const string TEMPLATE_OFFERS = 'assistant.template_offers';

    /** Druhy kontroly pro kontrolní volání ({@see CheckKind}). */
    public const string CHECK_KINDS = 'assistant.check_kinds';

    /** Rozhodnutí brány ({@see GateDecision}). */
    public const string DECISIONS = 'assistant.decisions';

    /** Kroky brány ({@see GateStep}), sloupce tabulky v pořadí, ve kterém se brána ptá. */
    public const string GATE_STEPS = 'assistant.gate_steps';

    /** Důvody zálohy ({@see TurnFallback}). */
    public const string FALLBACKS = 'assistant.fallbacks';

    /** Pojistky tahu bez modelu ({@see TurnSkip}). */
    public const string SKIPS = 'assistant.skips';

    /** Subjekty složky myslícího tahu ({@see DossierSubject}). */
    public const string DOSSIER_SUBJECTS = 'assistant.dossier_subjects';

    /** Zdroje otevřených věcí složky ({@see OpenItemSource}). */
    public const string OPEN_ITEMS = 'assistant.open_items';

    public function register(): void
    {
        $this->app->tag([CustomerMode::class, TradesmanMode::class, DictationMode::class, WatcherMode::class, DrawerSearchMode::class], self::MODES);
        $this->app->tag([RoomTurnSubject::class, ConversationTurnSubject::class, JobTurnSubject::class, CompanyTurnSubject::class, DrawerSearchTurnSubject::class], self::SUBJECTS);
        $this->app->tag([SubjectSource::class, FollowUpSource::class, CueSource::class], self::SOURCES);
        $this->app->tag([MessageStart::class, CueStart::class], self::STARTS);
        $this->app->tag([
            AskForDecisionTool::class, AskTradesmanTool::class, FreeSlotsTool::class, HoldAppointmentTool::class, JobStatusTool::class, NoteFromCustomerTool::class, OpenEnquiryTool::class, OpenJobsTool::class, UpdateEnquiryBriefTool::class, UpdateJobBriefTool::class, ProposeRoomAssignmentTool::class, ReplyCustomerTool::class, SendCustomerTemplateTool::class, WriteCustomerTool::class, SaveCustomerContactTool::class, SaveJobAddressTool::class, SuggestOtherTimeTool::class, ConfirmOfferedTimeTool::class, WithdrawHeldTimeTool::class, RefuseContactTool::class,
            DayScheduleTool::class, WeekScheduleTool::class, AlternativeSlotsTool::class, MonthScheduleTool::class, FreeTimeTool::class, VisitsTool::class, NamePersonTool::class, PersonContactTool::class, CloseHandoffTool::class, DraftCustomerMessageTool::class, WithdrawProposalTool::class, WithdrawOwnProposalTool::class, SkipCustomerReplyTool::class, StaySilentTool::class, RevisitAtTool::class, NotifyTradesmanTool::class, WakeSubjectTool::class, RememberTool::class, ForgetMemoryTool::class, ProposeRuleTool::class,
            SearchRecordsTool::class, ListRecordsTool::class, GetRecordTool::class, GetTotalTool::class, AnswerSearchTool::class,
        ], self::TOOLS);
        $this->app->tag([PersonSubject::class, JobSubject::class, TradesmanSubject::class, NoSubject::class], self::REMEMBER_SUBJECTS);
        $this->app->tag([InfoClaim::class, PublicProfileClaim::class, PriceClaim::class, SlotClaim::class, FreeWindowClaim::class, AppointmentClaim::class, AcceptedTimeClaim::class, DatedTopicClaim::class, HandoffClaim::class, RelayedTermsClaim::class, RelayedDiscountClaim::class, CorrectsMessageClaim::class, AgreementClaim::class, TradesmanSaidClaim::class], self::CLAIM_KINDS);
        $this->app->tag([TomorrowConfirmOffer::class, ReceiptConfirmationOffer::class, AppointmentConfirmedOffer::class, StillConfirmingOffer::class, ConfirmReminderOffer::class, ApologyTwoSlotsOffer::class, ApologyNoSlotsOffer::class], self::TEMPLATE_OFFERS);
        $this->app->tag([CustomerReplyCheck::class, SearchAnswerCheck::class, ConversationAnswerCheck::class, DictatedMessageCheck::class, InitiatedMessageCheck::class], self::CHECK_KINDS);
        $this->app->tag([ModeAllowlistStep::class, SourceStep::class, ToolInputStep::class, CharsetStep::class, CustomerScopeStep::class, RiskClassStep::class, ClaimsStep::class, SilentCustomerStep::class], self::GATE_STEPS);
        $this->app->tag([ExecuteDecision::class, ExecuteAndNotifyDecision::class, ProposeDecision::class, RejectDecision::class], self::DECISIONS);
        $this->app->tag([
            ToolLimitFallback::class, NoCustomerReplyFallback::class, NoDecisionFallback::class, UnrecoverableRecordFallback::class,
            RetriesExhaustedFallback::class, ResumeLimitFallback::class, InputsGoneFallback::class, NotStartedFallback::class, RetryLimitFallback::class,
            DailyTurnCapFallback::class, OverDailyTurnCapFallback::class, ReducedModeFallback::class, OverReducedModeFallback::class, TurnBudgetFallback::class,
        ], self::FALLBACKS);
        // Úsporný režim první: posílá zákazníkovi nejvýš jedno potvrzení za den, denní strop by nad ním přidal šablonu předání.
        $this->app->tag([ReducedModeSkip::class, DailyTurnCap::class], self::SKIPS);

        // Šablony zpráv tahu jsou moduly registru odchozích zpráv (#215).
        $this->app->tag([HandoffTemplate::class, ReplyPendingTemplate::class, PrincipalWillReplyTemplate::class, ReceiptConfirmationTemplate::class], RoomsServiceProvider::TEMPLATES);
        $this->app->tag([SilentModeQuestion::class], RoomsServiceProvider::QUESTIONS);
        $this->app->bind(OpenJobDocuments::class, NoOpenJobDocuments::class);

        $this->app->singleton(TurnModes::class, fn (Application $app) => new TurnModes($app->tagged(self::MODES), $app->make(Channels::class)));
        $this->app->singleton(TurnTools::class, fn (Application $app) => new TurnTools($app->tagged(self::TOOLS)));
        RememberSubjects::bind($this->app, self::REMEMBER_SUBJECTS);
        ClaimKinds::bind($this->app, self::CLAIM_KINDS);
        TemplateOffers::bind($this->app, self::TEMPLATE_OFFERS);
        CheckKinds::bind($this->app, self::CHECK_KINDS);
        TurnSubjects::bind($this->app, self::SUBJECTS);
        TurnSources::bind($this->app, self::SOURCES);
        TurnStarts::bind($this->app, self::STARTS);
        TurnSkips::bind($this->app, self::SKIPS);
        GateDecisions::bind($this->app, self::DECISIONS);
        GateSteps::bind($this->app, self::GATE_STEPS);
        $this->app->singleton(TurnFallbacks::class, fn (Application $app) => new TurnFallbacks($app->tagged(self::FALLBACKS)));

        $this->app->bind(ToolGate::class, GateTable::class);
        $this->app->bind(Script::class, CompanyScript::class);
        $this->app->bind(MemoryRecall::class, HeldMemoryRecall::class);
        $this->app->bind(TurnOrigins::class, ModeTurnOrigins::class);
        // Schválená karta s odpovědí ověří tvrzení stejným modulem jako nástroj (#630).
        $this->app->bind(ApprovedClaims::class, ReplyClaims::class);
        // Větu o změnách v rozhovoru skládá tah `tradesman` (#461), záloha z kódu je uvnitř.
        $this->app->bind(ChangeSentence::class, TurnChangeSentence::class);

        // Třikrát zahozený druh návrhu k zákazníkovi se zapamatuje (#228) dřív, než spouštěč podnětů probudí myslící tah.
        $this->app->tag([RememberRejectedKind::class], WatcherServiceProvider::CUE_PREPARATIONS);
        $this->app->tag([RoomTurnTrigger::class, RoomUnassignmentSettlement::class, FollowUpTrigger::class, CustomerLeftWaiting::class, WithdrawMootCards::class, ConversationTurnTrigger::class, ChangeSentenceTrigger::class, ConversationSummaryTrigger::class], EventsServiceProvider::CONSUMERS);
    }

    /** Kontroly při startu aplikace: {@see StartupChecks}. */
    public function boot(): void
    {
        $this->app->booted(fn (Application $app) => StartupChecks::run($app, fn () => $app->make(ChangeSentenceModel::class)->assertSupported()));
    }
}
