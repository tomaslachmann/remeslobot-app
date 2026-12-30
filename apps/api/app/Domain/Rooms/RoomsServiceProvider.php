<?php

namespace App\Domain\Rooms;

use App\Domain\Actions\ActionsServiceProvider;
use App\Domain\Ai\StartupCheck;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\PeopleServiceProvider;
use App\Domain\Rooms\Channels\Channel;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Channels\Email\EmailChannel;
use App\Domain\Rooms\Channels\Email\EmailTransport;
use App\Domain\Rooms\Channels\Email\Subject\Writer\SubjectWriter;
use App\Domain\Rooms\Channels\Phone\PhoneChannel;
use App\Domain\Rooms\Channels\Portal\PortalChannel;
use App\Domain\Rooms\Channels\Share\ShareChannel;
use App\Domain\Rooms\Channels\Sms\SmsChannel;
use App\Domain\Rooms\Channels\Sms\SmsTransport;
use App\Domain\Rooms\Channels\Storefront\Authors\Assistant\AssistantAuthor;
use App\Domain\Rooms\Channels\Storefront\Authors\Customer\CustomerAuthor;
use App\Domain\Rooms\Channels\Storefront\Authors\StorefrontAuthor;
use App\Domain\Rooms\Channels\Storefront\Authors\StorefrontAuthors;
use App\Domain\Rooms\Channels\Storefront\Authors\Tradesman\TradesmanAuthor;
use App\Domain\Rooms\Channels\Storefront\StorefrontChannel;
use App\Domain\Rooms\Channels\Storefront\StorefrontTransport;
use App\Domain\Rooms\Channels\Transport;
use App\Domain\Rooms\Channels\Transports;
use App\Domain\Rooms\Deliveries\InboundDelivery;
use App\Domain\Rooms\Events\MessagePlaced;
use App\Domain\Rooms\Events\MessageReceived;
use App\Domain\Rooms\Events\MessageScreened;
use App\Domain\Rooms\Events\RoomAssigned;
use App\Domain\Rooms\Events\RoomUnassigned;
use App\Domain\Rooms\HeldMessages\HeldNumberKnown;
use App\Domain\Rooms\InboundQuarantine\QuarantineTrigger;
use App\Domain\Rooms\InboundQuarantine\StaleQuarantineCommand;
use App\Domain\Rooms\InboundRouting\InboundRoute;
use App\Domain\Rooms\InboundRouting\InboundRoutes;
use App\Domain\Rooms\JobChoice\JobChoice;
use App\Domain\Rooms\Outbound\Consumers\RecordMessageSteps;
use App\Domain\Rooms\Outbound\Dispatch\DispatchCommand;
use App\Domain\Rooms\Outbound\Events\MessageHeld;
use App\Domain\Rooms\Outbound\Events\MessageQueued;
use App\Domain\Rooms\Outbound\Events\MessageStatusChanged;
use App\Domain\Rooms\Outbound\Events\ResendBlocked;
use App\Domain\Rooms\Outbound\Limits\Initiated\InitiatedLimit;
use App\Domain\Rooms\Outbound\Limits\OutboundLimit;
use App\Domain\Rooms\Outbound\Limits\OutboundLimits;
use App\Domain\Rooms\Outbound\Links\MessageLink;
use App\Domain\Rooms\Outbound\Links\MessageLinks;
use App\Domain\Rooms\Outbound\Origins\Assistant\AssistantOrigin;
use App\Domain\Rooms\Outbound\Origins\Handoff\HandoffOrigin;
use App\Domain\Rooms\Outbound\Origins\MessageOrigin;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\Origins\Reply\ReplyOrigin;
use App\Domain\Rooms\Outbound\Origins\ReplyPending\ReplyPendingOrigin;
use App\Domain\Rooms\Outbound\Origins\Tradesman\TradesmanOrigin;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\Questions\AskTradesman;
use App\Domain\Rooms\Outbound\Questions\Limit\LimitQuestion;
use App\Domain\Rooms\Outbound\Questions\Resend\ResendQuestion;
use App\Domain\Rooms\Outbound\Questions\Weekend\WeekendQuestion;
use App\Domain\Rooms\Outbound\Questions\WithdrawalQuestion;
use App\Domain\Rooms\Outbound\Questions\WithdrawalQuestions;
use App\Domain\Rooms\Outbound\Rechecks\CustomerWrote\CustomerWroteRecheck;
use App\Domain\Rooms\Outbound\Rechecks\Recheck;
use App\Domain\Rooms\Outbound\Rechecks\Rechecks;
use App\Domain\Rooms\Outbound\Returned\ReturnedChanges;
use App\Domain\Rooms\Outbound\Returned\ReturnedMatter;
use App\Domain\Rooms\Outbound\Returned\ReturnedMatters;
use App\Domain\Rooms\Outbound\TemplateAreas\AccountantPack\AccountantPackArea;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\AppointmentsArea;
use App\Domain\Rooms\Outbound\TemplateAreas\InvoiceFacts\InvoiceFactsArea;
use App\Domain\Rooms\Outbound\TemplateAreas\MessageReceipts\MessageReceiptsArea;
use App\Domain\Rooms\Outbound\TemplateAreas\Messages\MessagesArea;
use App\Domain\Rooms\Outbound\TemplateAreas\Money\MoneyArea;
use App\Domain\Rooms\Outbound\TemplateAreas\Papers\PapersArea;
use App\Domain\Rooms\Outbound\TemplateAreas\QuoteFollowUps\QuoteFollowUpsArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateAreas;
use App\Domain\Rooms\Outbound\TemplateAttachments\TemplateAttachment;
use App\Domain\Rooms\Outbound\TemplateAttachments\TemplateAttachments;
use App\Domain\Rooms\Outbound\TemplateImages\TemplateImage;
use App\Domain\Rooms\Outbound\TemplateImages\TemplateImages;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\Outbound\TemplateSubjects\TemplateSubject;
use App\Domain\Rooms\Outbound\TemplateSubjects\TemplateSubjects;
use App\Domain\Rooms\Outbound\TemplateWordings\TemplateWordingChanged;
use App\Domain\Rooms\Outbound\Windows\Company\CompanyWindow;
use App\Domain\Rooms\Outbound\Windows\MessageWindow;
use App\Domain\Rooms\Outbound\Windows\MessageWindows;
use App\Domain\Rooms\Outbound\Windows\Weekends\WeekendWindow;
use App\Domain\Rooms\PersonErasure\RoomsErasureStep;
use App\Domain\Rooms\PersonMerge\RoomsMergeStep;
use App\Domain\Rooms\Screening\PrivateContact\PrivateContactScreen;
use App\Domain\Rooms\Screening\SenderScreen;
use App\Domain\Rooms\Screening\SenderScreens;
use App\Domain\Rooms\Screening\TeamMember\TeamMemberScreen;
use App\Domain\Rules\Kinds\MessageAreas;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Modul místností: kanály a jejich odeslání, filtry odesílatelů, odchozí zprávy (původy,
 * přeověření, strop zahajovaných zpráv, dispečer) a typy událostí.
 */
final class RoomsServiceProvider extends ServiceProvider
{
    /** Kanály ({@see Channel}) se registrují pod tímto tagem. */
    public const string CHANNELS = 'rooms.channels';

    /**
     * Filtry odesílatelů ({@see SenderScreen}) se registrují pod tímto tagem: čísla členů firmy
     * a soukromé kontakty (#237).
     */
    public const string SENDER_SCREENS = 'rooms.sender_screens';

    /** Směrování příchozí zprávy do místnosti jiného člověka ({@see InboundRoute}, #137), v modulu, kterému vztah patří. */
    public const string INBOUND_ROUTES = 'rooms.inbound_routes';

    /** Odeslání kanálů ({@see Transport}); kanál bez odeslání nechá zprávy ve frontě. */
    public const string TRANSPORTS = 'rooms.transports';

    /** Autoři odchozích zpráv výlohy ({@see StorefrontAuthor}). */
    public const string STOREFRONT_AUTHORS = 'rooms.storefront_authors';

    /** Původy odchozí zprávy ({@see MessageOrigin}). */
    public const string ORIGINS = 'rooms.origins';

    /** Přeověření zahajované zprávy před odesláním ({@see Recheck}), v modulu, kterému patří. */
    public const string RECHECKS = 'rooms.rechecks';

    /** Věci, po jejichž vrácené změně se řeší neodeslaná zpráva ({@see ReturnedMatter}), v modulu, kterému patří. */
    public const string RETURNED_MATTERS = 'rooms.returned_matters';

    /** Stropy odchozích zpráv ({@see OutboundLimit}). */
    public const string LIMITS = 'rooms.outbound_limits';

    /** Otázky řemeslníkovi po stažení odchozí zprávy ({@see WithdrawalQuestion}). */
    public const string QUESTIONS = 'rooms.outbound_questions';

    /** Okna zahajovaných zpráv podle obsahu ({@see MessageWindow}). */
    public const string WINDOWS = 'rooms.outbound_windows';

    /** Šablony zpráv zákazníkovi ({@see MessageTemplate}), v modulu, kterému patří. */
    public const string TEMPLATES = 'rooms.message_templates';

    /** Odkazy v odchozích zprávách ({@see MessageLink}, #277), v modulu, kterému patří. */
    public const string LINKS = 'rooms.message_links';

    /** Oblasti zpráv ({@see TemplateArea}): oblast šablony a oblast dohody „nikdy nezahajuj“ (#260). */
    public const string TEMPLATE_AREAS = 'rooms.template_areas';

    /** Předměty e-mailu podle šablony zprávy ({@see TemplateSubject}, #2006), v modulu šablony. */
    public const string TEMPLATE_SUBJECTS = 'rooms.email_template_subjects';

    /** Přílohy e-mailu podle šablony zprávy ({@see TemplateAttachment}, #2036), v modulu šablony. */
    public const string TEMPLATE_ATTACHMENTS = 'rooms.email_template_attachments';

    /** Obrázky ve zprávě podle šablony ({@see TemplateImage}, #1595), v modulu šablony. */
    public const string TEMPLATE_IMAGES = 'rooms.template_images';

    public function register(): void
    {
        $this->app->tag([StorefrontChannel::class, SmsChannel::class, EmailChannel::class, PhoneChannel::class, ShareChannel::class, PortalChannel::class], self::CHANNELS);
        $this->app->tag([RoomsMergeStep::class], PeopleServiceProvider::MERGE_STEPS);
        $this->app->tag([RoomsErasureStep::class], PeopleServiceProvider::ERASURE_STEPS);

        // Channels má vlastní konstruktor (křížová kontrola s druhy identifikátorů).
        $this->app->singleton(Channels::class, fn (Application $app) => new Channels($app->tagged(self::CHANNELS), $app->make(IdentifierTypes::class)));

        // Ne singleton: testy přidávají filtry pod tag a registr se má sestavit znovu.
        $this->app->tag([TeamMemberScreen::class, PrivateContactScreen::class], self::SENDER_SCREENS);
        $this->app->bind(SenderScreens::class, fn (Application $app) => new SenderScreens($app->tagged(self::SENDER_SCREENS)));
        $this->app->bind(InboundRoutes::class, fn (Application $app) => new InboundRoutes($app->tagged(self::INBOUND_ROUTES)));

        // Ne singletony: testy přidávají moduly pod tag a registr se má sestavit znovu.
        $this->app->tag([StorefrontTransport::class, SmsTransport::class, EmailTransport::class], self::TRANSPORTS);
        $this->app->bind(Transports::class, fn (Application $app) => new Transports($app->tagged(self::TRANSPORTS), $app->make(Channels::class)));
        $this->app->tag([CustomerWroteRecheck::class], self::RECHECKS);
        $this->app->bind(Rechecks::class, fn (Application $app) => new Rechecks($app->tagged(self::RECHECKS)));
        $this->app->bind(ReturnedMatters::class, fn (Application $app) => new ReturnedMatters($app->tagged(self::RETURNED_MATTERS)));
        $this->app->tag([InitiatedLimit::class], self::LIMITS);
        $this->app->bind(OutboundLimits::class, fn (Application $app) => new OutboundLimits($app->tagged(self::LIMITS)));
        $this->app->tag([LimitQuestion::class, ResendQuestion::class, WeekendQuestion::class], self::QUESTIONS);
        $this->app->bind(WithdrawalQuestions::class, fn (Application $app) => new WithdrawalQuestions($app->tagged(self::QUESTIONS)));
        $this->app->tag([CompanyWindow::class, WeekendWindow::class], self::WINDOWS);
        $this->app->bind(MessageWindows::class, fn (Application $app) => new MessageWindows($app->tagged(self::WINDOWS)));
        $this->app->bind(MessageTemplates::class, fn (Application $app) => new MessageTemplates($app->tagged(self::TEMPLATES)));
        $this->app->bind(MessageLinks::class, fn (Application $app) => new MessageLinks($app->tagged(self::LINKS)));
        // Ne singleton: testy přidávají moduly pod tag a registr se má sestavit znovu. Moduly registrují domény šablon (#2007).
        $this->app->bind(TemplateSubjects::class, fn (Application $app) => new TemplateSubjects($app->tagged(self::TEMPLATE_SUBJECTS)));
        $this->app->bind(TemplateAttachments::class, fn (Application $app) => new TemplateAttachments($app->tagged(self::TEMPLATE_ATTACHMENTS)));
        $this->app->bind(TemplateImages::class, fn (Application $app) => new TemplateImages($app->tagged(self::TEMPLATE_IMAGES)));
        // Předmět e-mailu od modelu má vlastní nastavení modelu (`email.subject`): start ho ověří.
        $this->app->tag([SubjectWriter::class], StartupCheck::TAG);
        // Jeden seznam oblastí: oblasti šablon jsou zároveň oblastmi akcí (#1613).
        $this->app->tag([AppointmentsArea::class, MoneyArea::class, InvoiceFactsArea::class, MessagesArea::class, MessageReceiptsArea::class, AccountantPackArea::class, QuoteFollowUpsArea::class, PapersArea::class], [self::TEMPLATE_AREAS, ActionsServiceProvider::ACTION_AREAS]);
        TemplateAreas::bind($this->app, self::TEMPLATE_AREAS);
        $this->app->bind(MessageAreas::class, TemplateAreas::class);
        $this->app->tag([AssistantOrigin::class, TradesmanOrigin::class, ReplyOrigin::class, HandoffOrigin::class, ReplyPendingOrigin::class], self::ORIGINS);
        $this->app->singleton(MessageOrigins::class, fn (Application $app) => new MessageOrigins($app->tagged(self::ORIGINS)));

        $this->app->tag([AssistantAuthor::class, CustomerAuthor::class, TradesmanAuthor::class], self::STOREFRONT_AUTHORS);
        StorefrontAuthors::bind($this->app, self::STOREFRONT_AUTHORS);

        $this->app->tag([RecordMessageSteps::class, AskTradesman::class, QuarantineTrigger::class, HeldNumberKnown::class, JobChoice::class, ReturnedChanges::class], EventsServiceProvider::CONSUMERS);
        $this->app->bind(OutboundMessages::class, OutboundQueue::class);

        $this->app->tag([TemplateWordingChanged::class, MessageReceived::class, MessageScreened::class, MessagePlaced::class, RoomAssigned::class, RoomUnassigned::class, MessageQueued::class, MessageStatusChanged::class, MessageHeld::class, ResendBlocked::class], EventsServiceProvider::TYPES);
    }

    public function boot(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            // Evidence doručení po retenci (ADR 0040, #241): řádek zmizí nejvýš hodinu po konci retence.
            $schedule->command('model:prune', ['--model' => [InboundDelivery::class]])->hourlyAt(35);
        });

        if ($this->app->runningInConsole()) {
            $this->commands([DispatchCommand::class, StaleQuarantineCommand::class]);
        }
    }
}
