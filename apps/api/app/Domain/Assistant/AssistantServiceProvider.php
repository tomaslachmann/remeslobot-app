<?php

namespace App\Domain\Assistant;

use App\Domain\Ai\Models;
use App\Domain\Ai\StartupCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\CheckKind;
use App\Domain\Assistant\ClaimChecks\Kinds\CheckKinds;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\CustomerReply\CustomerReplyCheck;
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
use App\Domain\Assistant\Fallbacks\ContactPerson\ContactPersonFallback;
use App\Domain\Assistant\Fallbacks\DailyTurnCap\DailyTurnCapFallback;
use App\Domain\Assistant\Fallbacks\InputsGone\InputsGoneFallback;
use App\Domain\Assistant\Fallbacks\ModelUnavailable\ModelUnavailableFallback;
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
use App\Domain\Assistant\Fallbacks\UnfinishedReply\UnfinishedReplyFallback;
use App\Domain\Assistant\Fallbacks\UnrecoverableRecord\UnrecoverableRecordFallback;
use App\Domain\Assistant\FollowUp\LeftWaiting\CustomerLeftWaiting;
use App\Domain\Assistant\FollowUp\LeftWaiting\OriginalStands\OriginalStandsTemplate;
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
use App\Domain\Assistant\Handoff\DoneWrites\CancelCost\CancelCostSummary;
use App\Domain\Assistant\Handoff\DoneWrites\ClarifyCost\ClarifyCostSummary;
use App\Domain\Assistant\Handoff\DoneWrites\ForgetMemory\ForgetMemorySummary;
use App\Domain\Assistant\Handoff\DoneWrites\RecordCost\RecordCostSummary;
use App\Domain\Assistant\Handoff\DoneWrites\RecordPayment\RecordPaymentSummary;
use App\Domain\Assistant\Handoff\DoneWrites\Remember\RememberSummary;
use App\Domain\Assistant\Handoff\DoneWrites\SaveCustomerContact\SaveCustomerContactSummary;
use App\Domain\Assistant\Handoff\DoneWrites\SaveJobAddress\SaveJobAddressSummary;
use App\Domain\Assistant\Handoff\DoneWrites\WriteSummaries;
use App\Domain\Assistant\Handoff\DoneWrites\WriteSummary;
use App\Domain\Assistant\InitiatedMessage\Writing\CustomerWritings;
use App\Domain\Assistant\Modes\Customer\Channels\ChannelInstructions;
use App\Domain\Assistant\Modes\Customer\Channels\ChannelInstructionsRegistry;
use App\Domain\Assistant\Modes\Customer\Channels\Sms\SmsInstructions;
use App\Domain\Assistant\Modes\Customer\CustomerMode;
use App\Domain\Assistant\Modes\Dictation\DictationMode;
use App\Domain\Assistant\Modes\DrawerSearch\DrawerSearchMode;
use App\Domain\Assistant\Modes\Origins\ModeTurnOrigins;
use App\Domain\Assistant\Modes\Tradesman\Changes\ChangeSentenceModel;
use App\Domain\Assistant\Modes\Tradesman\Changes\ChangeSentenceTrigger;
use App\Domain\Assistant\Modes\Tradesman\Changes\TurnChangeSentence;
use App\Domain\Assistant\Modes\Tradesman\Summaries\ConversationSummaryTrigger;
use App\Domain\Assistant\Modes\Tradesman\TradesmanMode;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Modes\Watcher\WatcherMode;
use App\Domain\Assistant\Modes\Watcher\WatcherServiceProvider;
use App\Domain\Assistant\Modes\Watcher\Writing\WatcherWriting;
use App\Domain\Assistant\Outgoing\CustomerReply\CustomerReplyChannel;
use App\Domain\Assistant\Outgoing\Dictated\DictatedChannel;
use App\Domain\Assistant\Outgoing\InstructedMessage\InstructedMessageChannel;
use App\Domain\Assistant\Outgoing\OutgoingChannel;
use App\Domain\Assistant\Outgoing\OutgoingChannels;
use App\Domain\Assistant\Outgoing\SearchAnswer\SearchAnswerChannel;
use App\Domain\Assistant\Outgoing\TradesmanAnswer\TradesmanAnswerChannel;
use App\Domain\Assistant\Outgoing\WatcherMessage\WatcherMessageChannel;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Replies\ReceiptConfirmationTemplate;
use App\Domain\Assistant\Replies\ReplyPendingTemplate;
use App\Domain\Assistant\Script\CompanyScript;
use App\Domain\Assistant\Script\Script;
use App\Domain\Assistant\Skips\ContactPerson\ContactPersonSkip;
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
use App\Domain\Assistant\StepLog\DirectWrites\Absence\AbsenceStep;
use App\Domain\Assistant\StepLog\DirectWrites\AgreedAppointment\AgreedAppointmentStep;
use App\Domain\Assistant\StepLog\DirectWrites\AgreedReschedule\AgreedRescheduleStep;
use App\Domain\Assistant\StepLog\DirectWrites\BusyTime\BusyTimeStep;
use App\Domain\Assistant\StepLog\DirectWrites\CancelCost\CancelCostStep;
use App\Domain\Assistant\StepLog\DirectWrites\CancelEntry\CancelEntryStep;
use App\Domain\Assistant\StepLog\DirectWrites\CancelMistakenAppointment\CancelMistakenAppointmentStep;
use App\Domain\Assistant\StepLog\DirectWrites\ChangeJobStatus\ChangeJobStatusStep;
use App\Domain\Assistant\StepLog\DirectWrites\ChangeJobStatus\Watcher\ChangeJobStatusOnAnswerStep;
use App\Domain\Assistant\StepLog\DirectWrites\ClarifyCost\ClarifyCostStep;
use App\Domain\Assistant\StepLog\DirectWrites\CreateJob\CreateJobStep;
use App\Domain\Assistant\StepLog\DirectWrites\DirectWriteStep;
use App\Domain\Assistant\StepLog\DirectWrites\DirectWriteSteps;
use App\Domain\Assistant\StepLog\DirectWrites\DiscardDraft\DiscardDraftStep;
use App\Domain\Assistant\StepLog\DirectWrites\HeldAppointment\HeldAppointmentStep;
use App\Domain\Assistant\StepLog\DirectWrites\Notebook\NotebookStep;
use App\Domain\Assistant\StepLog\DirectWrites\ReadReceipt\ReadReceiptStep;
use App\Domain\Assistant\StepLog\DirectWrites\RecordCost\RecordCostStep;
use App\Domain\Assistant\StepLog\DirectWrites\RecordPerson\RecordPersonStep;
use App\Domain\Assistant\StepLog\DirectWrites\UpdateJob\UpdateJobStep;
use App\Domain\Assistant\StepLog\DirectWrites\UpdateJobContact\UpdateJobContactStep;
use App\Domain\Assistant\Subjects\Company\CompanyTurnSubject;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnTrigger;
use App\Domain\Assistant\Subjects\DrawerSearch\DrawerSearchTurnSubject;
use App\Domain\Assistant\Subjects\Job\JobTurnSubject;
use App\Domain\Assistant\Subjects\Job\OpenJobDocuments;
use App\Domain\Assistant\Subjects\Job\UnpaidJobDocuments;
use App\Domain\Assistant\Subjects\Room\FollowUp\FollowUpTrigger;
use App\Domain\Assistant\Subjects\Room\MootCards\WithdrawMootCards;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Subjects\Room\RoomTurnTrigger;
use App\Domain\Assistant\Subjects\Room\RoomUnassignmentSettlement;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\ToolMemory\ToolRecord;
use App\Domain\Assistant\Tools\Calculate\Operations\CalculationOperations;
use App\Domain\Assistant\Tools\ProposeRoomAssignment\WithdrawAssignedRoomCards;
use App\Domain\Assistant\Tools\Remember\Subjects\RememberSubject;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\HandoffTopics;
use App\Domain\Assistant\Tools\ReplyCustomer\Unsent\UnsentReplyNotice;
use App\Domain\Assistant\Tools\SkipCustomerReply\Undelivered\UndeliveredSkips;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnToolsServiceProvider;
use App\Domain\Conversation\Changes\ChangeSentence;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\Proposals\TurnOrigins;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\RoomsServiceProvider;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Modul tahu parťáka (#29): režimy, subjekty, nástroje, kroky a rozhodnutí brány a důvody zálohy
 * jako moduly v registrech, spouštěče tahů z příchozích zpráv místnosti, ze zpráv řemeslníka
 * v rozhovoru (#219), věta o změnách z tahu `tradesman` (#461) a dočasné vrstvy kontextu, které nahradí #28
 * (scénář) a #69 (paměť). Podněty, stráže a rozhodnutí Hlídače registruje {@see WatcherServiceProvider},
 * nástroje a jejich registry {@see TurnToolsServiceProvider}.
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

    /** Druhy kontroly pro kontrolní volání ({@see CheckKind}). */
    public const string CHECK_KINDS = 'assistant.check_kinds';

    /** Kanály odchozího textu ({@see OutgoingChannel}, #1737). */
    public const string OUTGOING_CHANNELS = 'assistant.outgoing_channels';

    /** Psaní zákazníkovi z `write_customer` podle režimu tahu ({@see CustomerWritings}, #1997). */
    public const string CUSTOMER_WRITINGS = 'assistant.customer_writings';

    /** Kroky v deníku za přímé zápisy nástrojů podle jména nástroje ({@see DirectWriteStep}, #1606). */
    public const string DIRECT_WRITE_STEPS = 'assistant.direct_write_steps';

    /** Věty o provedených zápisech nástrojů pro kartu předání podle jména nástroje ({@see WriteSummary}, #1726). */
    public const string WRITE_SUMMARIES = 'assistant.write_summaries';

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

    /** Druhy výpočtu kalkulačky `calculate` ({@see CalculationOperations}, #1890). */
    public const string CALCULATIONS = 'assistant.calculations';

    /** Témata předání v tvrzení `handoff` ({@see HandoffTopics}, #64). */
    public const string HANDOFF_TOPICS = 'assistant.handoff_topics';

    /** Pokyny kanálu odpovědi v režimu zákazník podle jména kanálu ({@see ChannelInstructions}, #1036). */
    public const string CUSTOMER_CHANNEL_INSTRUCTIONS = 'assistant.customer_channel_instructions';

    public function register(): void
    {
        $this->app->tag([CustomerMode::class, TradesmanMode::class, DictationMode::class, WatcherMode::class, DrawerSearchMode::class], self::MODES);
        $this->app->tag([RoomTurnSubject::class, ConversationTurnSubject::class, JobTurnSubject::class, CompanyTurnSubject::class, DrawerSearchTurnSubject::class], self::SUBJECTS);
        $this->app->tag([SubjectSource::class, FollowUpSource::class, CueSource::class], self::SOURCES);
        $this->app->tag([MessageStart::class, CueStart::class], self::STARTS);
        $this->app->tag([CustomerReplyCheck::class, SearchAnswerCheck::class, ConversationAnswerCheck::class, InitiatedMessageCheck::class], self::CHECK_KINDS);
        $this->app->tag([CustomerReplyChannel::class, WatcherMessageChannel::class, InstructedMessageChannel::class, SearchAnswerChannel::class, DictatedChannel::class, TradesmanAnswerChannel::class], self::OUTGOING_CHANNELS);
        $this->app->tag([WatcherWriting::class, TradesmanWriting::class], self::CUSTOMER_WRITINGS);
        $this->app->tag([BusyTimeStep::class, AbsenceStep::class, CancelEntryStep::class, AgreedAppointmentStep::class, HeldAppointmentStep::class, CancelMistakenAppointmentStep::class, AgreedRescheduleStep::class, RecordPersonStep::class, CreateJobStep::class, ChangeJobStatusStep::class, ChangeJobStatusOnAnswerStep::class, DiscardDraftStep::class, UpdateJobStep::class, UpdateJobContactStep::class, RecordCostStep::class, ReadReceiptStep::class, ClarifyCostStep::class, CancelCostStep::class, NotebookStep::class], self::DIRECT_WRITE_STEPS);
        $this->app->tag([RecordCostSummary::class, CancelCostSummary::class, ClarifyCostSummary::class, ForgetMemorySummary::class, RememberSummary::class, RecordPaymentSummary::class, SaveCustomerContactSummary::class, SaveJobAddressSummary::class], self::WRITE_SUMMARIES);
        $this->app->tag([ModeAllowlistStep::class, SourceStep::class, ToolInputStep::class, CharsetStep::class, CustomerScopeStep::class, RiskClassStep::class, ClaimsStep::class, SilentCustomerStep::class], self::GATE_STEPS);
        $this->app->tag([ExecuteDecision::class, ExecuteAndNotifyDecision::class, ProposeDecision::class, RejectDecision::class], self::DECISIONS);
        $this->app->tag([
            ToolLimitFallback::class, NoCustomerReplyFallback::class, NoDecisionFallback::class, UnrecoverableRecordFallback::class, RetriesExhaustedFallback::class, ResumeLimitFallback::class, InputsGoneFallback::class, NotStartedFallback::class, RetryLimitFallback::class,
            DailyTurnCapFallback::class, OverDailyTurnCapFallback::class, ReducedModeFallback::class, OverReducedModeFallback::class, TurnBudgetFallback::class, UnfinishedReplyFallback::class, ContactPersonFallback::class, ModelUnavailableFallback::class,
        ], self::FALLBACKS);
        // Úsporný režim první: posílá zákazníkovi nejvýš jedno potvrzení za den, denní strop by nad ním přidal šablonu předání.
        $this->app->tag([ReducedModeSkip::class, DailyTurnCap::class, ContactPersonSkip::class], self::SKIPS);
        $this->app->tag([SmsInstructions::class], self::CUSTOMER_CHANNEL_INSTRUCTIONS);

        // Šablony zpráv tahu jsou moduly registru odchozích zpráv (#215).
        $this->app->tag([HandoffTemplate::class, ReplyPendingTemplate::class, PrincipalWillReplyTemplate::class, OriginalStandsTemplate::class, ReceiptConfirmationTemplate::class], RoomsServiceProvider::TEMPLATES);
        $this->app->tag([SilentModeQuestion::class], RoomsServiceProvider::QUESTIONS);
        $this->app->bind(OpenJobDocuments::class, UnpaidJobDocuments::class);

        $this->app->singleton(TurnModes::class, fn (Application $app) => new TurnModes($app->tagged(self::MODES), $app->make(Channels::class), $app->make(Models::class)));
        CheckKinds::bind($this->app, self::CHECK_KINDS);
        OutgoingChannels::bind($this->app, self::OUTGOING_CHANNELS);
        CustomerWritings::bind($this->app, self::CUSTOMER_WRITINGS);
        DirectWriteSteps::bind($this->app, self::DIRECT_WRITE_STEPS);
        WriteSummaries::bind($this->app, self::WRITE_SUMMARIES);
        TurnSubjects::bind($this->app, self::SUBJECTS);
        TurnSources::bind($this->app, self::SOURCES);
        TurnStarts::bind($this->app, self::STARTS);
        TurnSkips::bind($this->app, self::SKIPS);
        GateDecisions::bind($this->app, self::DECISIONS);
        GateSteps::bind($this->app, self::GATE_STEPS);
        ChannelInstructionsRegistry::bind($this->app, self::CUSTOMER_CHANNEL_INSTRUCTIONS);
        $this->app->singleton(TurnFallbacks::class, fn (Application $app) => new TurnFallbacks($app->tagged(self::FALLBACKS)));

        $this->app->bind(ToolGate::class, GateTable::class);
        $this->app->bind(Script::class, CompanyScript::class);
        $this->app->bind(MemoryRecall::class, HeldMemoryRecall::class);
        $this->app->bind(TurnOrigins::class, ModeTurnOrigins::class);
        // Větu o změnách v rozhovoru skládá tah `tradesman` (#461), záloha z kódu je uvnitř.
        $this->app->bind(ChangeSentence::class, TurnChangeSentence::class);
        $this->app->tag([ChangeSentenceModel::class], StartupCheck::TAG);

        $this->app->tag([RoomTurnTrigger::class, RoomUnassignmentSettlement::class, FollowUpTrigger::class, CustomerLeftWaiting::class, WithdrawMootCards::class, WithdrawAssignedRoomCards::class, ConversationTurnTrigger::class, ChangeSentenceTrigger::class, ConversationSummaryTrigger::class, UnsentReplyNotice::class, UndeliveredSkips::class], EventsServiceProvider::CONSUMERS);
    }

    public function boot(): void
    {
        $this->app->booted(fn (Application $app) => StartupChecks::run($app));
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            // Paměť nástrojů (#1660): řádek zmizí nejvýš hodinu po konci retence (ADR 0040).
            $schedule->command('model:prune', ['--model' => [ToolRecord::class]])->hourlyAt(15);
        });
    }
}
