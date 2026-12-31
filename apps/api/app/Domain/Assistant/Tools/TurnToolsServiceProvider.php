<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Ai\StartupCheck;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\StepLog\DirectWrites\RevokeAccess\RevokeAccessStep;
use App\Domain\Assistant\Tools\AddPriceListItem\AddPriceListItemTool;
use App\Domain\Assistant\Tools\AgreedTime\Cancel\CancelAgreedTimeTool;
use App\Domain\Assistant\Tools\AgreedTime\Change\ChangeAppointmentTimeTool;
use App\Domain\Assistant\Tools\AlternativeSlots\AlternativeSlotsTool;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\AnswerCard\Outcome\EventLogWait;
use App\Domain\Assistant\Tools\AnswerCard\Outcome\EventWait;
use App\Domain\Assistant\Tools\AnswerContactQuestion\AnswerContactQuestionTool;
use App\Domain\Assistant\Tools\AnswerSearch\AnswerSearchTool;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\AssignDocumentToJob\AssignDocumentToJobTool;
use App\Domain\Assistant\Tools\AssistantPairs\ChooseAssistantPairTool;
use App\Domain\Assistant\Tools\AssistantPairs\OfferAssistantPairsTool;
use App\Domain\Assistant\Tools\BankAccounts\BankAccountsTool;
use App\Domain\Assistant\Tools\Calculate\CalculateTool;
use App\Domain\Assistant\Tools\CalculateDate\CalculateDateTool;
use App\Domain\Assistant\Tools\CancelAppointment\CancelAppointmentTool;
use App\Domain\Assistant\Tools\CancelCalendarEntry\CancelCalendarEntryTool;
use App\Domain\Assistant\Tools\CancelCost\CancelCostTool;
use App\Domain\Assistant\Tools\CancelMistakenAppointment\CancelMistakenAppointmentTool;
use App\Domain\Assistant\Tools\ChangeJobStatus\ChangeJobStatusTool;
use App\Domain\Assistant\Tools\ChangeJobStatus\Watcher\ChangeJobStatusOnAnswerTool;
use App\Domain\Assistant\Tools\ChangePriceListItemPrice\ChangePriceListItemPriceTool;
use App\Domain\Assistant\Tools\ClarifyCost\ClarifyCostTool;
use App\Domain\Assistant\Tools\CloseHandoff\CloseHandoffTool;
use App\Domain\Assistant\Tools\ConfirmOfferedTime\ConfirmOfferedTimeTool;
use App\Domain\Assistant\Tools\CreateAppointment\CreateAppointmentTool;
use App\Domain\Assistant\Tools\CreateJob\CreateJobTool;
use App\Domain\Assistant\Tools\DaySchedule\DayScheduleTool;
use App\Domain\Assistant\Tools\Devices\DevicesTool;
use App\Domain\Assistant\Tools\DiscardDraft\DiscardDraftTool;
use App\Domain\Assistant\Tools\DiscountQuote\DiscountQuoteTool;
use App\Domain\Assistant\Tools\DocumentsWithoutJob\DocumentsWithoutJobTool;
use App\Domain\Assistant\Tools\DraftHandoverProtocol\DraftHandoverProtocolTool;
use App\Domain\Assistant\Tools\DraftPaper\DraftPaperTool;
use App\Domain\Assistant\Tools\DraftQuote\DraftQuoteTool;
use App\Domain\Assistant\Tools\EditPriceListItem\EditPriceListItemTool;
use App\Domain\Assistant\Tools\EndRule\EndRuleTool;
use App\Domain\Assistant\Tools\EnquiryBrief\Customer\UpdateEnquiryBriefTool;
use App\Domain\Assistant\Tools\EnquiryBrief\Tradesman\UpdateJobBriefTool;
use App\Domain\Assistant\Tools\ExportCompanyData\ExportCompanyDataTool;
use App\Domain\Assistant\Tools\ForgetMemory\ForgetMemoryTool;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Assistant\Tools\FreeTime\FreeTimeTool;
use App\Domain\Assistant\Tools\GetAccountOverview\GetAccountOverviewTool;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\GetTotal\GetTotalTool;
use App\Domain\Assistant\Tools\JobDetails\JobDetailsTool;
use App\Domain\Assistant\Tools\JobWorkBalance\JobWorkBalanceTool;
use App\Domain\Assistant\Tools\ListCalendarEntries\ListCalendarEntriesTool;
use App\Domain\Assistant\Tools\ListJobs\ListJobsTool;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\MonthSchedule\MonthScheduleTool;
use App\Domain\Assistant\Tools\NamePerson\NamePersonTool;
use App\Domain\Assistant\Tools\Notebook\NotebookTool;
use App\Domain\Assistant\Tools\NoteFromCustomer\NoteFromCustomerTool;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use App\Domain\Assistant\Tools\OfferAccess\OfferAccessTool;
use App\Domain\Assistant\Tools\OfferAppointment\OfferAppointmentTool;
use App\Domain\Assistant\Tools\OfferAppointment\OfferedTimeText;
use App\Domain\Assistant\Tools\OpenEnquiry\OpenEnquiryTool;
use App\Domain\Assistant\Tools\OpenPersonRoom\OpenPersonRoomTool;
use App\Domain\Assistant\Tools\PersonContact\PersonContactTool;
use App\Domain\Assistant\Tools\PrepareAccountantPack\PrepareAccountantPackTool;
use App\Domain\Assistant\Tools\ProposeAccountDeletion\ProposeAccountDeletionTool;
use App\Domain\Assistant\Tools\ProposeAccountNameForms\ProposeAccountNameFormsTool;
use App\Domain\Assistant\Tools\ProposeBankAccount\ProposeBankAccountTool;
use App\Domain\Assistant\Tools\ProposeBillingDetails\ProposeBillingDetailsTool;
use App\Domain\Assistant\Tools\ProposeCompanyDetails\ProposeCompanyDetailsTool;
use App\Domain\Assistant\Tools\ProposeCreditNote\ProposeCreditNoteTool;
use App\Domain\Assistant\Tools\ProposeDeviceSignOut\ProposeDeviceSignOutTool;
use App\Domain\Assistant\Tools\ProposeHomeBase\ProposeHomeBaseTool;
use App\Domain\Assistant\Tools\ProposeInvoice\ProposeInvoiceTool;
use App\Domain\Assistant\Tools\ProposeOverageCap\ProposeOverageCapTool;
use App\Domain\Assistant\Tools\ProposePersonErasure\ProposePersonErasureTool;
use App\Domain\Assistant\Tools\ProposePersonMerge\ProposePersonMergeTool;
use App\Domain\Assistant\Tools\ProposeRoomAssignment\ProposeRoomAssignmentTool;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Assistant\Tools\ProposeRuleTemplates\ProposeRuleTemplatesTool;
use App\Domain\Assistant\Tools\ProposeTemplateWording\ProposeTemplateWordingTool;
use App\Domain\Assistant\Tools\ProposeTradeAndRegion\ProposeTradeAndRegionTool;
use App\Domain\Assistant\Tools\ProposeTradesmanAddress\ProposeTradesmanAddressTool;
use App\Domain\Assistant\Tools\ProposeTradesmanSalutation\ProposeTradesmanSalutationTool;
use App\Domain\Assistant\Tools\ProposeWorkingHours\ProposeWorkingHoursTool;
use App\Domain\Assistant\Tools\QuoteAcceptanceLink\SendQuoteAcceptanceLinkTool;
use App\Domain\Assistant\Tools\ReadFile\ReadFileTool;
use App\Domain\Assistant\Tools\ReadPriceList\ReadPriceListTool;
use App\Domain\Assistant\Tools\ReadReceipt\ReadReceiptTool;
use App\Domain\Assistant\Tools\RecordAbsence\RecordAbsenceTool;
use App\Domain\Assistant\Tools\RecordAgreedAppointment\RecordAgreedAppointmentTool;
use App\Domain\Assistant\Tools\RecordAgreedReschedule\RecordAgreedRescheduleTool;
use App\Domain\Assistant\Tools\RecordBusyTime\RecordBusyTimeTool;
use App\Domain\Assistant\Tools\RecordCost\RecordCostTool;
use App\Domain\Assistant\Tools\RecordPayment\RecordPaymentTool;
use App\Domain\Assistant\Tools\RecordPayment\Watcher\RecordPaymentOnAnswerTool;
use App\Domain\Assistant\Tools\RecordPerson\RecordPersonTool;
use App\Domain\Assistant\Tools\RefuseContact\RefuseContactTool;
use App\Domain\Assistant\Tools\RelayBillingDetails\RelayBillingDetailsTool;
use App\Domain\Assistant\Tools\Remember\RememberTool;
use App\Domain\Assistant\Tools\RemindInvoice\RemindInvoiceTool;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\Discount\WithdrawStaleDiscountCards;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Invoice\Outdated\OutdatedBalanceNotices;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Quote\Outdated\OutdatedPriceNotices;
use App\Domain\Assistant\Tools\ReplyCustomer\Rechecks\LostSupport\LostSupportRecheck;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\RescheduleAppointment\RescheduleAppointmentTool;
use App\Domain\Assistant\Tools\ResendDocument\ResendDocumentTool;
use App\Domain\Assistant\Tools\RetirePriceListItem\RetirePriceListItemTool;
use App\Domain\Assistant\Tools\ReversePayment\ReversePaymentTool;
use App\Domain\Assistant\Tools\RevisitAt\RevisitAtTool;
use App\Domain\Assistant\Tools\RevokeAccess\RevokeAccessTool;
use App\Domain\Assistant\Tools\SaveCustomerContact\SaveCustomerContactTool;
use App\Domain\Assistant\Tools\SaveJobAddress\SaveJobAddressTool;
use App\Domain\Assistant\Tools\SearchBusinessRegister\SearchBusinessRegisterTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\SendAccountantPack\SendAccountantPackTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Assistant\Tools\SendQuote\SendQuoteTool;
use App\Domain\Assistant\Tools\SkipCustomerReply\SkipCustomerReplyTool;
use App\Domain\Assistant\Tools\StaySilent\StaySilentTool;
use App\Domain\Assistant\Tools\SuggestOtherTime\SuggestOtherTimeTool;
use App\Domain\Assistant\Tools\UpdateJob\UpdateJobTool;
use App\Domain\Assistant\Tools\UpdateJobContact\UpdateJobContactTool;
use App\Domain\Assistant\Tools\Visits\VisitsTool;
use App\Domain\Assistant\Tools\WakeSubject\WakeSubjectTool;
use App\Domain\Assistant\Tools\WeekSchedule\WeekScheduleTool;
use App\Domain\Assistant\Tools\WithdrawHeldTime\WithdrawHeldTimeTool;
use App\Domain\Assistant\Tools\WithdrawProposal\Watcher\WithdrawOwnProposalTool;
use App\Domain\Assistant\Tools\WithdrawProposal\WithdrawProposalTool;
use App\Domain\Assistant\Tools\WithdrawQuote\WithdrawQuoteTool;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\PriceList\Photos\PricePhotoReader;
use App\Domain\Proposals\Commands\CustomerReply\ApprovedClaims;
use App\Domain\Proposals\Commands\OfferedTimeMessage\OfferedTimeMessages;
use App\Domain\Rooms\RoomsServiceProvider;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Nástroje parťáka. Musí být registrovaný hned za `AssistantServiceProvider` a před Hlídačem, který pod stejný tag
 * přidává své nástroje: pořadí tagu je pořadí nástrojů. Nový nástroj je nový modul v `Tools/<Nástroj>` a registrace
 * tady; registry uvnitř nástrojů jsou v {@see TurnToolRegistriesServiceProvider} a {@see TurnToolOperationsServiceProvider}.
 */
final class TurnToolsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([PricePhotoReader::class], StartupCheck::TAG);
        $this->app->tag([
            AskForDecisionTool::class,
            AskTradesmanTool::class,
            FreeSlotsTool::class,
            CreateAppointmentTool::class,
            JobDetailsTool::class,
            DocumentsWithoutJobTool::class,
            NoteFromCustomerTool::class,
            OpenEnquiryTool::class,
            ListJobsTool::class,
            UpdateEnquiryBriefTool::class,
            UpdateJobBriefTool::class,
            CreateJobTool::class,
            UpdateJobTool::class,
            UpdateJobContactTool::class,
            ProposeRoomAssignmentTool::class,
            ReplyCustomerTool::class,
            SendCustomerTemplateTool::class,
            WriteCustomerTool::class,
            SaveCustomerContactTool::class,
            SaveJobAddressTool::class,
            SuggestOtherTimeTool::class,
            ConfirmOfferedTimeTool::class,
            WithdrawHeldTimeTool::class,
            CancelAgreedTimeTool::class,
            ChangeAppointmentTimeTool::class,
            RefuseContactTool::class,
            DayScheduleTool::class,
            WeekScheduleTool::class,
            AlternativeSlotsTool::class,
            MonthScheduleTool::class,
            FreeTimeTool::class,
            VisitsTool::class,
            NamePersonTool::class,
            OfferAssistantPairsTool::class, ChooseAssistantPairTool::class,
            RecordPersonTool::class,
            PersonContactTool::class,
            OpenPersonRoomTool::class,
            AnswerContactQuestionTool::class,
            CloseHandoffTool::class,
            AnswerCardTool::class,
            RecordAgreedAppointmentTool::class,
            OfferAppointmentTool::class,
            CancelAppointmentTool::class,
            CancelMistakenAppointmentTool::class,
            RescheduleAppointmentTool::class,
            RecordAgreedRescheduleTool::class,
            ChangeJobStatusTool::class,
            ChangeJobStatusOnAnswerTool::class,
            WithdrawProposalTool::class,
            WithdrawOwnProposalTool::class,
            SkipCustomerReplyTool::class,
            StaySilentTool::class,
            RevisitAtTool::class,
            NotifyTradesmanTool::class,
            WakeSubjectTool::class,
            RememberTool::class,
            ForgetMemoryTool::class,
            ProposeRuleTool::class,
            EndRuleTool::class,
            ProposePersonErasureTool::class,
            ProposePersonMergeTool::class,
            RecordCostTool::class,
            RecordBusyTimeTool::class,
            RecordAbsenceTool::class,
            ListCalendarEntriesTool::class,
            CancelCalendarEntryTool::class,
            RecordPaymentTool::class,
            RecordPaymentOnAnswerTool::class,
            ReversePaymentTool::class,
            ReadFileTool::class,
            ReadPriceListTool::class,
            ReadReceiptTool::class,
            ClarifyCostTool::class,
            CancelCostTool::class,
            NotebookTool::class,
            DiscardDraftTool::class,
            AssignDocumentToJobTool::class,
            ProposeCreditNoteTool::class,
            SearchBusinessRegisterTool::class,
            ProposeBillingDetailsTool::class,
            RelayBillingDetailsTool::class,
            ProposeCompanyDetailsTool::class,
            ProposeBankAccountTool::class,
            AddPriceListItemTool::class,
            ChangePriceListItemPriceTool::class,
            EditPriceListItemTool::class,
            RetirePriceListItemTool::class,
            BankAccountsTool::class,
            ProposeInvoiceTool::class,
            DraftQuoteTool::class,
            SendQuoteTool::class,
            DiscountQuoteTool::class,
            ResendDocumentTool::class,
            RemindInvoiceTool::class,
            SendAccountantPackTool::class,
            PrepareAccountantPackTool::class,
            ExportCompanyDataTool::class,
            WithdrawQuoteTool::class,
            SendQuoteAcceptanceLinkTool::class,
            DraftHandoverProtocolTool::class,
            DraftPaperTool::class,
            SearchRecordsTool::class,
            ListRecordsTool::class,
            GetRecordTool::class,
            GetAccountOverviewTool::class,
            GetTotalTool::class,
            JobWorkBalanceTool::class,
            CalculateTool::class,
            CalculateDateTool::class,
            AnswerSearchTool::class,
            ProposeWorkingHoursTool::class,
            ProposeTradeAndRegionTool::class,
            ProposeTradesmanAddressTool::class,
            ProposeHomeBaseTool::class,
            ProposeAccountNameFormsTool::class,
            DevicesTool::class,
            ProposeDeviceSignOutTool::class,
            ProposeTemplateWordingTool::class,
            ProposeAccountDeletionTool::class,
            ProposeOverageCapTool::class,
            ProposeTradesmanSalutationTool::class,
            ProposeRuleTemplatesTool::class,
            OfferAccessTool::class,
            RevokeAccessTool::class,
        ], AssistantServiceProvider::TOOLS);
        $this->app->singleton(TurnTools::class, fn (Application $app) => new TurnTools($app->tagged(AssistantServiceProvider::TOOLS)));
        $this->app->tag([RevokeAccessStep::class], AssistantServiceProvider::DIRECT_WRITE_STEPS);
        $this->app->tag([WithdrawStaleDiscountCards::class, OutdatedPriceNotices::class, OutdatedBalanceNotices::class], EventsServiceProvider::CONSUMERS);
        $this->app->tag([LostSupportRecheck::class], RoomsServiceProvider::RECHECKS);
        // Schválená karta s odpovědí ověří tvrzení stejným modulem jako nástroj (#630).
        $this->app->bind(ApprovedClaims::class, ReplyClaims::class);
        $this->app->bind(OfferedTimeMessages::class, OfferedTimeText::class);
        $this->app->bind(EventWait::class, EventLogWait::class);
    }
}
