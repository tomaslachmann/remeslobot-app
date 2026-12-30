<?php

namespace App\Domain\Proposals;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\Memories\MemoriesServiceProvider;
use App\Domain\People\PeopleServiceProvider;
use App\Domain\Proposals\CardLines\CardLineEditors;
use App\Domain\Proposals\CardLines\Invoice\InvoiceCardLines;
use App\Domain\Proposals\CardLines\Quote\QuoteCardLines;
use App\Domain\Proposals\Commands\AddBankAccount\AddBankAccountCommand;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\Commands\AssignRoom\AssignRoomCommand;
use App\Domain\Proposals\Commands\CancelForTradesman\CancelForTradesmanCommand;
use App\Domain\Proposals\Commands\CancelWithoutMessage\CancelWithoutMessageCommand;
use App\Domain\Proposals\Commands\Chain\ChainCommand;
use App\Domain\Proposals\Commands\ConfirmAppointment\ConfirmAppointmentCommand;
use App\Domain\Proposals\Commands\ConfirmAppointment\Returned\ReturnedAppointment;
use App\Domain\Proposals\Commands\ContactJob\ContactJobCommand;
use App\Domain\Proposals\Commands\CorrectAccountNameForms\CorrectAccountNameFormsCommand;
use App\Domain\Proposals\Commands\CustomerReply\Contents\EndedTimeNotice\EndedTimeNoticeReply;
use App\Domain\Proposals\Commands\CustomerReply\Contents\OwnText\OwnTextReply;
use App\Domain\Proposals\Commands\CustomerReply\Contents\ReplyContent;
use App\Domain\Proposals\Commands\CustomerReply\Contents\ReplyContents;
use App\Domain\Proposals\Commands\CustomerReply\Contents\Template\TemplateReply;
use App\Domain\Proposals\Commands\CustomerReply\Contents\Written\WrittenReply;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Commands\DeclineAccess\DeclineAccessCommand;
use App\Domain\Proposals\Commands\DeclineAppointment\DeclineAppointmentCommand;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\DeleteAccount\DeleteAccountCommand;
use App\Domain\Proposals\Commands\DiscountQuote\DiscountQuoteCommand;
use App\Domain\Proposals\Commands\EndedTimeMessage\EndedTimeMessageCommand;
use App\Domain\Proposals\Commands\EndRule\EndRuleCommand;
use App\Domain\Proposals\Commands\ErasePerson\ErasePersonCommand;
use App\Domain\Proposals\Commands\ExtendAppointmentHold\ExtendAppointmentHoldCommand;
use App\Domain\Proposals\Commands\GrantAccess\GrantAccessCommand;
use App\Domain\Proposals\Commands\HoldForCustomer\HoldForCustomerCommand;
use App\Domain\Proposals\Commands\IssueCreditNote\IssueCreditNoteCommand;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\Commands\MergePersons\MergePersonsCommand;
use App\Domain\Proposals\Commands\MoveAppointments\MoveAppointmentsCommand;
use App\Domain\Proposals\Commands\OfferedTimeMessage\OfferedTimeMessageCommand;
use App\Domain\Proposals\Commands\PhoneContact\PhoneContactCommand;
use App\Domain\Proposals\Commands\ProposeAppointmentTime\ProposeAppointmentTimeCommand;
use App\Domain\Proposals\Commands\RecordPayment\RecordPaymentCommand;
use App\Domain\Proposals\Commands\ReleaseAppointment\ReleaseAppointmentCommand;
use App\Domain\Proposals\Commands\ReleaseLostCollision\ReleaseLostCollisionCommand;
use App\Domain\Proposals\Commands\RememberCustomerNote\RememberCustomerNoteCommand;
use App\Domain\Proposals\Commands\RemoveBankAccount\RemoveBankAccountCommand;
use App\Domain\Proposals\Commands\RemoveJobContact\RemoveJobContactCommand;
use App\Domain\Proposals\Commands\ResendDocument\ResendDocumentCommand;
use App\Domain\Proposals\Commands\ResendMessage\ResendMessageCommand;
use App\Domain\Proposals\Commands\RestoreAccount\RestoreAccountCommand;
use App\Domain\Proposals\Commands\ReversePayment\Returned\ReturnedInvoice;
use App\Domain\Proposals\Commands\ReversePayment\ReversePaymentCommand;
use App\Domain\Proposals\Commands\SendAccountantPack\SendAccountantPackCommand;
use App\Domain\Proposals\Commands\SendOverInitiatedLimit\SendOverInitiatedLimitCommand;
use App\Domain\Proposals\Commands\SendQuote\Returned\ReturnedQuote;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Proposals\Commands\SetCompanyDetails\SetCompanyDetailsCommand;
use App\Domain\Proposals\Commands\SetCompanyDetailsFromRegister\Recheck\RecheckRegisterCommand;
use App\Domain\Proposals\Commands\SetCompanyDetailsFromRegister\SetCompanyDetailsFromRegisterCommand;
use App\Domain\Proposals\Commands\SetCompanyWorkingHours\SetCompanyWorkingHoursCommand;
use App\Domain\Proposals\Commands\SetDefaultBankAccount\SetDefaultBankAccountCommand;
use App\Domain\Proposals\Commands\SetHomeBase\SetHomeBaseCommand;
use App\Domain\Proposals\Commands\SetMemberWorkingHours\SetMemberWorkingHoursCommand;
use App\Domain\Proposals\Commands\SetOverageCap\SetOverageCapCommand;
use App\Domain\Proposals\Commands\SetPersonBillingDetails\SetPersonBillingDetailsCommand;
use App\Domain\Proposals\Commands\SetTemplateWording\SetTemplateWordingCommand;
use App\Domain\Proposals\Commands\SettleInvoiceReminder\SettleInvoiceReminderCommand;
use App\Domain\Proposals\Commands\SetTradeAndRegion\SetTradeAndRegionCommand;
use App\Domain\Proposals\Commands\SetTradesmanAddress\SetTradesmanAddressCommand;
use App\Domain\Proposals\Commands\SetTradesmanSalutation\SetTradesmanSalutationCommand;
use App\Domain\Proposals\Commands\SignOutDevice\DeviceSignedOutWithdrawal;
use App\Domain\Proposals\Commands\SignOutDevice\SignOutDeviceCommand;
use App\Domain\Proposals\Commands\SignOutDevice\WithdrawSignedOutDeviceCards;
use App\Domain\Proposals\Commands\WeekendReminders\WeekendRemindersCommand;
use App\Domain\Proposals\Commands\WithdrawQuote\WithdrawQuoteCommand;
use App\Domain\Proposals\ContactJob\ContactJobQuestion;
use App\Domain\Proposals\Events\AnswerRelayRequested;
use App\Domain\Proposals\Events\ProposalAnswered;
use App\Domain\Proposals\Events\ProposalCancelOffered;
use App\Domain\Proposals\Events\ProposalCommandStepExecuted;
use App\Domain\Proposals\Events\ProposalRaised;
use App\Domain\Proposals\Events\ProposalReminded;
use App\Domain\Proposals\Events\ProposalSettled;
use App\Domain\Proposals\Events\ProposalSignatureRequested;
use App\Domain\Proposals\Events\ProposalWithdrawn;
use App\Domain\Proposals\Execution\ProposalExecutor;
use App\Domain\Proposals\FollowUps\CancelOffer\OfferCancel;
use App\Domain\Proposals\FollowUps\FollowUp;
use App\Domain\Proposals\FollowUps\FollowUps;
use App\Domain\Proposals\FollowUps\Reminder\RemindOnce;
use App\Domain\Proposals\Internal\FollowUpCommand;
use App\Domain\Proposals\PersonErasure\ProposalsErasureStep;
use App\Domain\Proposals\PersonErasure\References\CardReferences;
use App\Domain\Proposals\PersonErasure\References\Documents\DocumentReference;
use App\Domain\Proposals\PersonErasure\References\Papers\PaperReference;
use App\Domain\Proposals\PersonErasure\References\Quotes\QuoteReference;
use App\Domain\Proposals\PhoneContact\PhoneContactQuestion;
use App\Domain\Proposals\Subjects\Appointment\AppointmentSubject;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Subjects\Export\ExportSubject;
use App\Domain\Proposals\Subjects\File\FileSubject;
use App\Domain\Proposals\Subjects\Job\JobSubject;
use App\Domain\Proposals\Subjects\Notebook\NotebookEntrySubject;
use App\Domain\Proposals\Subjects\ProposalSubject;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\Notice\NoticeOnce;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Proposals\Types\ProposalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\Question\Contents\AccessOffer\AccessOfferContent;
use App\Domain\Proposals\Types\Question\Contents\AppointmentRequest\RequestContent;
use App\Domain\Proposals\Types\Question\Contents\AppointmentTime\TimeContent;
use App\Domain\Proposals\Types\Question\Contents\AppointmentUnconfirmed\UnconfirmedContent;
use App\Domain\Proposals\Types\Question\Contents\CollisionResolution\CollisionResolutionContent;
use App\Domain\Proposals\Types\Question\Contents\ContactJob\ContactJobCard;
use App\Domain\Proposals\Types\Question\Contents\ContactJob\ContactJobContent;
use App\Domain\Proposals\Types\Question\Contents\CustomerNote\CustomerNoteContent;
use App\Domain\Proposals\Types\Question\Contents\CustomerNote\CustomerNoteTrace;
use App\Domain\Proposals\Types\Question\Contents\Handoff\HandoffContent;
use App\Domain\Proposals\Types\Question\Contents\Handoff\Payment\PaymentQuestions;
use App\Domain\Proposals\Types\Question\Contents\InitiatedLimit\InitiatedLimitContent;
use App\Domain\Proposals\Types\Question\Contents\Learning\LearningContent;
use App\Domain\Proposals\Types\Question\Contents\PhoneContact\PhoneContactCard;
use App\Domain\Proposals\Types\Question\Contents\PhoneContact\PhoneContactContent;
use App\Domain\Proposals\Types\Question\Contents\Text\TextContent;
use App\Domain\Proposals\Types\Question\Contents\WeekendReminders\WeekendRemindersContent;
use App\Domain\Proposals\Types\Question\QuestionContent;
use App\Domain\Proposals\Types\Question\QuestionContents;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Domain\Proposals\Withdrawals\CardEdit\CardEditWithdrawal;
use App\Domain\Proposals\Withdrawals\System\SystemWithdrawal;
use App\Domain\Proposals\Withdrawals\WithdrawalReasons;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Domain\Users\Devices\DeviceSignedOut;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Modul návrhů: druhy, navazující kroky, odložené příkazy, subjekty a obsahy otázky jako moduly v registrech,
 * typy událostí a exekutor. Nový druh, krok, příkaz nebo subjekt = nový modul a registrace tady.
 */
final class ProposalsServiceProvider extends ServiceProvider
{
    /** Druhy návrhů ({@see ProposalType}). */
    public const string TYPES = 'proposals.types';

    /** Navazující kroky bez odpovědi ({@see FollowUp}). */
    public const string FOLLOW_UPS = 'proposals.follow_ups';

    /** Odložené příkazy schválení ({@see DeferredCommand}). */
    public const string COMMANDS = 'proposals.commands';

    /** Subjekty, kam návrh patří ({@see ProposalSubject}). */
    public const string SUBJECTS = 'proposals.subjects';

    /** Obsahy otázky ({@see QuestionContent}). */
    public const string QUESTION_CONTENTS = 'proposals.question_contents';

    /** Obsahy odpovědi na kartě `customer_reply` ({@see ReplyContent}, #227). */
    public const string REPLY_CONTENTS = 'proposals.reply_contents';

    public function register(): void
    {
        $this->app->tag([NoticeType::class, QuestionType::class, ApprovalType::class], self::TYPES);
        $this->app->tag([RemindOnce::class, OfferCancel::class], self::FOLLOW_UPS);
        $this->app->tag([CustomerReplyCommand::class, ResendMessageCommand::class, SendOverInitiatedLimitCommand::class, ReleaseAppointmentCommand::class, ConfirmAppointmentCommand::class, DeclineAppointmentCommand::class, ReleaseLostCollisionCommand::class, ExtendAppointmentHoldCommand::class, ProposeAppointmentTimeCommand::class, HoldForCustomerCommand::class, OfferedTimeMessageCommand::class, MoveAppointmentsCommand::class, CancelForTradesmanCommand::class, CancelWithoutMessageCommand::class, EndedTimeMessageCommand::class, ChainCommand::class, WeekendRemindersCommand::class, RememberCustomerNoteCommand::class, AssignRoomCommand::class, AgreeRuleCommand::class, EndRuleCommand::class, MergePersonsCommand::class, RecordPaymentCommand::class, SettleInvoiceReminderCommand::class, SetPersonBillingDetailsCommand::class, SetCompanyDetailsCommand::class, SetCompanyDetailsFromRegisterCommand::class, IssueCreditNoteCommand::class, IssueInvoiceCommand::class, ReversePaymentCommand::class, RemoveJobContactCommand::class, AddBankAccountCommand::class, SetDefaultBankAccountCommand::class, RemoveBankAccountCommand::class], self::COMMANDS);
        $this->app->tag([RoomSubject::class, FileSubject::class, AppointmentSubject::class, ConversationSubject::class, JobSubject::class, NotebookEntrySubject::class, ExportSubject::class], self::SUBJECTS);
        $this->app->tag([SetCompanyWorkingHoursCommand::class, SetMemberWorkingHoursCommand::class, SetTradeAndRegionCommand::class, SetTradesmanAddressCommand::class, SetHomeBaseCommand::class, CorrectAccountNameFormsCommand::class, SetTradesmanSalutationCommand::class, SetTemplateWordingCommand::class, SignOutDeviceCommand::class, DeleteAccountCommand::class, ErasePersonCommand::class, RestoreAccountCommand::class, DeclineAccessCommand::class, GrantAccessCommand::class, PhoneContactCommand::class, ContactJobCommand::class, SetOverageCapCommand::class], self::COMMANDS);
        $this->app->tag([SendQuoteCommand::class, WithdrawQuoteCommand::class, DiscountQuoteCommand::class, ResendDocumentCommand::class, SendAccountantPackCommand::class], self::COMMANDS);
        // Pořadí obsahů je pořadí variant `payload` otázky v kontraktu API (#558).
        $this->app->tag([TextContent::class, CustomerNoteContent::class, WeekendRemindersContent::class, InitiatedLimitContent::class, HandoffContent::class, RequestContent::class, TimeContent::class, UnconfirmedContent::class, CollisionResolutionContent::class, LearningContent::class, AccessOfferContent::class, PhoneContactContent::class, ContactJobContent::class], self::QUESTION_CONTENTS);

        $this->app->tag([WrittenReply::class, TemplateReply::class, OwnTextReply::class, EndedTimeNoticeReply::class], self::REPLY_CONTENTS);

        $this->app->tag([ReturnedQuote::class, ReturnedInvoice::class, ReturnedAppointment::class], RoomsServiceProvider::RETURNED_MATTERS);
        $this->app->tag([CustomerNoteTrace::class], MemoriesServiceProvider::TRACES);
        $this->app->tag([ProposalsErasureStep::class], PeopleServiceProvider::ERASURE_STEPS);
        $this->app->tag([QuoteReference::class, DocumentReference::class, PaperReference::class], CardReferences::TAG);

        // Úprava položek z karty: faktura (#1490), nabídka (#1536).
        $this->app->tag([InvoiceCardLines::class, QuoteCardLines::class], CardLineEditors::TAG);
        // Důvody stažení karty, které Bára má v rozhovoru (#2055); stažení systémem bez člověka (#1717 A3).
        $this->app->tag([CardEditWithdrawal::class, SystemWithdrawal::class, DeviceSignedOutWithdrawal::class], WithdrawalReasons::TAG);

        $this->app->bind(ContactJobQuestion::class, ContactJobCard::class);
        $this->app->bind(PhoneContactQuestion::class, PhoneContactCard::class);
        $this->app->bind(CustomerPaymentQuestions::class, PaymentQuestions::class);
        $this->app->bind(ReturnedInvoiceQuestions::class, ReturnedInvoice::class);
        $this->app->bind(ReturnedQuoteQuestions::class, ReturnedQuote::class);
        ProposalTypes::bind($this->app, self::TYPES);
        FollowUps::bind($this->app, self::FOLLOW_UPS);
        DeferredCommands::bind($this->app, self::COMMANDS);
        ProposalSubjects::bind($this->app, self::SUBJECTS);
        QuestionContents::bind($this->app, self::QUESTION_CONTENTS);
        ReplyContents::bind($this->app, self::REPLY_CONTENTS);
        CardLineEditors::bind($this->app, CardLineEditors::TAG);
        CardReferences::bind($this->app, CardReferences::TAG);
        WithdrawalReasons::bind($this->app, WithdrawalReasons::TAG);
        $this->app->bind(TradesmanNotices::class, NoticeOnce::class);
        // Druh s neznámým navazujícím krokem je chyba registrace, ne až prvního návrhu.
        $this->app->afterResolving(ProposalTypes::class, fn (ProposalTypes $types, Application $app) => $types->assertFollowUps($app->make(FollowUps::class)));

        $this->app->tag([
            ProposalRaised::class, ProposalAnswered::class, AnswerRelayRequested::class, ProposalWithdrawn::class,
            ProposalReminded::class, ProposalCancelOffered::class, ProposalSettled::class, ProposalCommandStepExecuted::class, ProposalSignatureRequested::class,
        ], EventsServiceProvider::TYPES);
        $this->app->tag([ProposalExecutor::class], EventsServiceProvider::CONSUMERS);
    }

    public function boot(): void
    {
        // Karta odhlášení zařízení odhlášeného jinou cestou (#1633); zařízení je uživatele, ne firmy, proto mimo log událostí.
        Event::listen(DeviceSignedOut::class, WithdrawSignedOutDeviceCards::class);
        if ($this->app->runningInConsole()) {
            $this->commands([FollowUpCommand::class, RecheckRegisterCommand::class]);
        }
    }
}
