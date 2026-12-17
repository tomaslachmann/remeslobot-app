<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\Tools\AddPriceListItem\AddPriceListItemTool;
use App\Domain\Assistant\Tools\AgreedTime\Cancel\CancelAgreedTimeTool;
use App\Domain\Assistant\Tools\AgreedTime\Move\MoveAgreedTimeTool;
use App\Domain\Assistant\Tools\AlternativeSlots\AlternativeSlotsTool;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\AnswerCard\Outcome\EventLogWait;
use App\Domain\Assistant\Tools\AnswerCard\Outcome\EventWait;
use App\Domain\Assistant\Tools\AnswerContactQuestion\AnswerContactQuestionTool;
use App\Domain\Assistant\Tools\AnswerSearch\AnswerSearchTool;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\AssignDocumentToJob\AssignDocumentToJobTool;
use App\Domain\Assistant\Tools\BankAccounts\BankAccountsTool;
use App\Domain\Assistant\Tools\Calculate\CalculateTool;
use App\Domain\Assistant\Tools\Calculate\Operations\CalculationOperations;
use App\Domain\Assistant\Tools\Calculate\Operations\Divide\DivideOperation;
use App\Domain\Assistant\Tools\Calculate\Operations\Multiply\MultiplyOperation;
use App\Domain\Assistant\Tools\Calculate\Operations\Subtract\SubtractOperation;
use App\Domain\Assistant\Tools\Calculate\Operations\Sum\SumOperation;
use App\Domain\Assistant\Tools\CalculateDate\CalculateDateTool;
use App\Domain\Assistant\Tools\CalculateDate\Operations\CalendarOperations;
use App\Domain\Assistant\Tools\CalculateDate\Operations\Day\DayOperation;
use App\Domain\Assistant\Tools\CalculateDate\Operations\Difference\DifferenceOperation;
use App\Domain\Assistant\Tools\CalculateDate\Operations\Shift\ShiftOperation;
use App\Domain\Assistant\Tools\CalculateDate\Operations\WorkingDays\WorkingDaysOperation;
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
use App\Domain\Assistant\Tools\CreateJob\CreateJobTool;
use App\Domain\Assistant\Tools\DaySchedule\DayScheduleTool;
use App\Domain\Assistant\Tools\DiscardDraft\DiscardDraftTool;
use App\Domain\Assistant\Tools\DocumentsWithoutJob\DocumentsWithoutJobTool;
use App\Domain\Assistant\Tools\DraftCustomerMessage\DraftCustomerMessageTool;
use App\Domain\Assistant\Tools\DraftHandoverProtocol\DraftHandoverProtocolTool;
use App\Domain\Assistant\Tools\DraftQuote\DraftQuoteTool;
use App\Domain\Assistant\Tools\EditPriceListItem\EditPriceListItemTool;
use App\Domain\Assistant\Tools\EndRule\EndRuleTool;
use App\Domain\Assistant\Tools\EnquiryBrief\Customer\UpdateEnquiryBriefTool;
use App\Domain\Assistant\Tools\EnquiryBrief\Tradesman\UpdateJobBriefTool;
use App\Domain\Assistant\Tools\ForgetMemory\ForgetMemoryTool;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Assistant\Tools\FreeTime\FreeTimeTool;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\GetTotal\GetTotalTool;
use App\Domain\Assistant\Tools\HoldAppointment\HoldAppointmentTool;
use App\Domain\Assistant\Tools\JobDetails\JobDetailsTool;
use App\Domain\Assistant\Tools\ListCalendarEntries\ListCalendarEntriesTool;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\MonthSchedule\MonthScheduleTool;
use App\Domain\Assistant\Tools\NamePerson\NamePersonTool;
use App\Domain\Assistant\Tools\NoteFromCustomer\NoteFromCustomerTool;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use App\Domain\Assistant\Tools\OfferAppointment\OfferAppointmentTool;
use App\Domain\Assistant\Tools\OfferAppointment\OfferedTimeText;
use App\Domain\Assistant\Tools\OpenEnquiry\OpenEnquiryTool;
use App\Domain\Assistant\Tools\OpenJobs\OpenJobsTool;
use App\Domain\Assistant\Tools\OpenPersonRoom\OpenPersonRoomTool;
use App\Domain\Assistant\Tools\PersonContact\PersonContactTool;
use App\Domain\Assistant\Tools\ProposeBankAccount\ProposeBankAccountTool;
use App\Domain\Assistant\Tools\ProposeBillingDetails\ProposeBillingDetailsTool;
use App\Domain\Assistant\Tools\ProposeCompanyDetails\ProposeCompanyDetailsTool;
use App\Domain\Assistant\Tools\ProposeCreditNote\ProposeCreditNoteTool;
use App\Domain\Assistant\Tools\ProposeInvoice\ProposeInvoiceTool;
use App\Domain\Assistant\Tools\ProposePersonMerge\ProposePersonMergeTool;
use App\Domain\Assistant\Tools\ProposeRoomAssignment\ProposeRoomAssignmentTool;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Assistant\Tools\ProposeRuleTemplates\ProposeRuleTemplatesTool;
use App\Domain\Assistant\Tools\ProposeTradeAndRegion\ProposeTradeAndRegionTool;
use App\Domain\Assistant\Tools\ProposeTradesmanAddress\ProposeTradesmanAddressTool;
use App\Domain\Assistant\Tools\ProposeWorkingHours\ProposeWorkingHoursTool;
use App\Domain\Assistant\Tools\QuoteAcceptanceLink\SendQuoteAcceptanceLinkTool;
use App\Domain\Assistant\Tools\ReadReceipt\ReadReceiptTool;
use App\Domain\Assistant\Tools\RecordAbsence\RecordAbsenceTool;
use App\Domain\Assistant\Tools\RecordAgreedAppointment\RecordAgreedAppointmentTool;
use App\Domain\Assistant\Tools\RecordAgreedReschedule\RecordAgreedRescheduleTool;
use App\Domain\Assistant\Tools\RecordBusyTime\RecordBusyTimeTool;
use App\Domain\Assistant\Tools\RecordCost\RecordCostTool;
use App\Domain\Assistant\Tools\RecordPayment\RecordPaymentTool;
use App\Domain\Assistant\Tools\RecordPayment\Watcher\RecordPaymentOnAnswerTool;
use App\Domain\Assistant\Tools\RecordPerson\Operations\PersonOperations;
use App\Domain\Assistant\Tools\RecordPerson\Operations\PreferChannel\PreferChannelOperation;
use App\Domain\Assistant\Tools\RecordPerson\Operations\Record\RecordOperation;
use App\Domain\Assistant\Tools\RecordPerson\Operations\RemoveContact\RemoveContactOperation;
use App\Domain\Assistant\Tools\RecordPerson\RecordPersonTool;
use App\Domain\Assistant\Tools\RefuseContact\RefuseContactTool;
use App\Domain\Assistant\Tools\RelayBillingDetails\RelayBillingDetailsTool;
use App\Domain\Assistant\Tools\Remember\RememberTool;
use App\Domain\Assistant\Tools\Remember\Subjects\Job\JobSubject;
use App\Domain\Assistant\Tools\Remember\Subjects\None\NoSubject;
use App\Domain\Assistant\Tools\Remember\Subjects\Person\PersonSubject;
use App\Domain\Assistant\Tools\Remember\Subjects\RememberSubjects;
use App\Domain\Assistant\Tools\Remember\Subjects\Tradesman\TradesmanSubject;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\AcceptedTime\AcceptedTimeClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Agreement\AgreementClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Appointment\AppointmentClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\CorrectsMessage\CorrectsMessageClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\DatedTopic\DatedTopicClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\FreeWindow\FreeWindowClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\HandoffClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\Complaint\ComplaintTopic;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\Discount\DiscountTopic;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\Discount\WithdrawStaleDiscountCards;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\HandoffTopics;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\Other\OtherTopic;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\WorkDate\WorkDateTopic;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Info\InfoClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Invoice\InvoiceClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\InvoiceLines\InvoiceLinesClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Price\PriceClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\PublicProfile\PublicProfileClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Quote\QuoteClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\QuoteAcceptanceLink\QuoteAcceptanceLinkClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\RelayedDiscount\RelayedDiscountClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\RelayedTerms\RelayedTermsClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Slot\SlotClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\TradesmanSaid\TradesmanSaidClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\RescheduleAppointment\RescheduleAppointmentTool;
use App\Domain\Assistant\Tools\ResendDocument\ResendDocumentTool;
use App\Domain\Assistant\Tools\RetirePriceListItem\RetirePriceListItemTool;
use App\Domain\Assistant\Tools\ReversePayment\ReversePaymentTool;
use App\Domain\Assistant\Tools\RevisitAt\RevisitAtTool;
use App\Domain\Assistant\Tools\SaveCustomerContact\SaveCustomerContactTool;
use App\Domain\Assistant\Tools\SaveJobAddress\SaveJobAddressTool;
use App\Domain\Assistant\Tools\SearchBusinessRegister\SearchBusinessRegisterTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Assistant\Tools\SendQuote\SendQuoteTool;
use App\Domain\Assistant\Tools\SkipCustomerReply\SkipCustomerReplyTool;
use App\Domain\Assistant\Tools\StaySilent\StaySilentTool;
use App\Domain\Assistant\Tools\SuggestOtherTime\SuggestOtherTimeTool;
use App\Domain\Assistant\Tools\UpdateJob\UpdateJobTool;
use App\Domain\Assistant\Tools\UpdateJobContact\Operations\Add\AddContactOperation;
use App\Domain\Assistant\Tools\UpdateJobContact\Operations\JobContactOperations;
use App\Domain\Assistant\Tools\UpdateJobContact\Operations\Remove\RemoveJobContactOperation;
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
use App\Domain\Proposals\Commands\CustomerReply\ApprovedClaims;
use App\Domain\Proposals\Commands\OfferedTimeMessage\OfferedTimeMessages;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Nástroje parťáka a registry, které patří jen jim: subjekty paměti nástroje `remember`, druhy tvrzení
 * `reply_customer` a témata předání. Vyčleněné z `AssistantServiceProvider`, který přerostl strop délky; hodnoty
 * tagů (konstanty zůstávají u modulu tahu) ani chování registrů se nemění. Musí být registrovaný hned za
 * `AssistantServiceProvider` a před Hlídačem, který pod stejný tag přidává své nástroje: pořadí tagu je pořadí
 * nástrojů. Nový nástroj je nový modul v `Tools/<Nástroj>` a registrace tady.
 */
final class TurnToolsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([
            AskForDecisionTool::class,
            AskTradesmanTool::class,
            FreeSlotsTool::class,
            HoldAppointmentTool::class,
            JobDetailsTool::class,
            DocumentsWithoutJobTool::class,
            NoteFromCustomerTool::class,
            OpenEnquiryTool::class,
            OpenJobsTool::class,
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
            MoveAgreedTimeTool::class,
            RefuseContactTool::class,
            DayScheduleTool::class,
            WeekScheduleTool::class,
            AlternativeSlotsTool::class,
            MonthScheduleTool::class,
            FreeTimeTool::class,
            VisitsTool::class,
            NamePersonTool::class,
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
            DraftCustomerMessageTool::class,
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
            ProposePersonMergeTool::class,
            RecordCostTool::class,
            RecordBusyTimeTool::class,
            RecordAbsenceTool::class,
            ListCalendarEntriesTool::class,
            CancelCalendarEntryTool::class,
            RecordPaymentTool::class,
            RecordPaymentOnAnswerTool::class,
            ReversePaymentTool::class,
            ReadReceiptTool::class,
            ClarifyCostTool::class,
            CancelCostTool::class,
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
            ResendDocumentTool::class,
            WithdrawQuoteTool::class,
            SendQuoteAcceptanceLinkTool::class,
            DraftHandoverProtocolTool::class,
            SearchRecordsTool::class,
            ListRecordsTool::class,
            GetRecordTool::class,
            GetTotalTool::class,
            CalculateTool::class,
            CalculateDateTool::class,
            AnswerSearchTool::class,
            ProposeWorkingHoursTool::class,
            ProposeTradeAndRegionTool::class,
            ProposeTradesmanAddressTool::class,
            ProposeRuleTemplatesTool::class,
        ], AssistantServiceProvider::TOOLS);
        $this->app->singleton(TurnTools::class, fn (Application $app) => new TurnTools($app->tagged(AssistantServiceProvider::TOOLS)));
        $this->app->tag([PersonSubject::class, JobSubject::class, TradesmanSubject::class, NoSubject::class], AssistantServiceProvider::REMEMBER_SUBJECTS);
        RememberSubjects::bind($this->app, AssistantServiceProvider::REMEMBER_SUBJECTS);
        $this->app->tag([InfoClaim::class, PublicProfileClaim::class, PriceClaim::class, SlotClaim::class, FreeWindowClaim::class, AppointmentClaim::class, AcceptedTimeClaim::class, QuoteClaim::class, QuoteAcceptanceLinkClaim::class, InvoiceClaim::class, InvoiceLinesClaim::class, DatedTopicClaim::class, HandoffClaim::class, RelayedTermsClaim::class, RelayedDiscountClaim::class, CorrectsMessageClaim::class, AgreementClaim::class, TradesmanSaidClaim::class], AssistantServiceProvider::CLAIM_KINDS);
        ClaimKinds::bind($this->app, AssistantServiceProvider::CLAIM_KINDS);
        $this->app->tag([SumOperation::class, SubtractOperation::class, MultiplyOperation::class, DivideOperation::class], AssistantServiceProvider::CALCULATIONS);
        CalculationOperations::bind($this->app, AssistantServiceProvider::CALCULATIONS);
        $this->app->tag([DayOperation::class, ShiftOperation::class, DifferenceOperation::class, WorkingDaysOperation::class], CalendarOperations::TAG);
        CalendarOperations::bind($this->app, CalendarOperations::TAG);
        $this->app->tag([RecordOperation::class, RemoveContactOperation::class, PreferChannelOperation::class], PersonOperations::TAG);
        PersonOperations::bind($this->app, PersonOperations::TAG);
        $this->app->tag([AddContactOperation::class, RemoveJobContactOperation::class], JobContactOperations::TAG);
        JobContactOperations::bind($this->app, JobContactOperations::TAG);
        $this->app->tag([DiscountTopic::class, ComplaintTopic::class, WorkDateTopic::class, OtherTopic::class], AssistantServiceProvider::HANDOFF_TOPICS);
        HandoffTopics::bind($this->app, AssistantServiceProvider::HANDOFF_TOPICS);
        $this->app->tag([WithdrawStaleDiscountCards::class], EventsServiceProvider::CONSUMERS);
        // Schválená karta s odpovědí ověří tvrzení stejným modulem jako nástroj (#630).
        $this->app->bind(ApprovedClaims::class, ReplyClaims::class);
        $this->app->bind(OfferedTimeMessages::class, OfferedTimeText::class);
        $this->app->bind(EventWait::class, EventLogWait::class);
    }
}
