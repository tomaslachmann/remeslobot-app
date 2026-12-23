<?php

namespace Tests\Support;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Appointments\Reminders\ReminderTemplate as AppointmentReminder;
use App\Domain\Appointments\Templates\AppointmentTime;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Company\Company;
use App\Domain\People\Actions\SetReplyMode;
use App\Domain\People\ReplyMode;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rooms\Channels\Email\EmailTransport;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Actions\UndoMessage;
use App\Domain\Rooms\Outbound\ApprovedReply;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Settings\SetInitiationWindow;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\Outbound\Templates\RenderedTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Domain\Sms\Drivers\Fake\FakeSmsSender;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\DatabaseClock;
use App\Support\Time\Timezone;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Outbound\PaidRecheck;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\Outbound\VisitTemplate;

/**
 * Harness pro testy odchozích zpráv (#36): zákazník, který napsal daným kanálem, zpráva
 * parťáka přes hranici {@see CustomerOutbox}, čas firmy (Praha) a jeden běh plánovače.
 * Odeslání e-mailu (do #38) i přeověření „zaplatil“ jsou moduly registrované jen v testu;
 * SMS jde přes fake ovladač portu SMS.
 */
final class Outbound
{
    /** Od kdy platí okno zpráv nastavené v testu ({@see self::window()}). */
    private const string WINDOW_FROM = '2026-01-01 00:00:00 UTC';

    /** Kolikáté okno test nastavuje: každé další platí o sekundu později, nahrazená verze tak není prázdná. */
    private static int $windows = 0;

    public static function registerTestModules(): void
    {
        // Místo odeslání e-mailu přes falešný ovladač testovací poskytovatel, kterým test řídí výsledek (jméno v registru je
        // jedinečné, proto náhrada, ne druhý modul). Skutečný EmailTransport pokrývá jen tests/Integration/Email/EmailTransportTest.
        app()->bind(EmailTransport::class, fn () => new TestTransport('email'));
        app()->tag([PaidRecheck::class], RoomsServiceProvider::RECHECKS);
        app()->tag([ReminderTemplate::class, VisitTemplate::class], RoomsServiceProvider::TEMPLATES);
        // Registry, které drží odeslání kanálů z konstruktoru, se postaví znovu: příjem zprávy je sestaví už sám (filtr
        // odesílatelů `private_contact` umí založit kartu, #238), takže test s místností založenou dřív by jel na skutečném.
        foreach ([ProposalTypes::class, DeferredCommands::class, TurnModes::class, TurnSubjects::class, TurnTools::class] as $registry) {
            app()->forgetInstance($registry);
        }
        TestTransport::reset();
        PaidRecheck::$paid = [];
    }

    /** Vrátí hodiny PHP i databáze do skutečného času. */
    public static function resetClock(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        DatabaseClock::reset();
    }

    /** Místní čas firmy v Praze (`2026-11-03 20:00`, úterý), na hodinách PHP i databáze (#756 A5). */
    public static function at(string $local): CarbonImmutable
    {
        $now = CarbonImmutable::parse($local, 'Europe/Prague');
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);
        DatabaseClock::freeze($now);

        return $now;
    }

    /**
     * Hodiny databáze v místním čase `$database`, hodiny PHP jinde (`$php`): server aplikace má jiný čas
     * než databáze (víc serverů, migrace `room_messages_database_clock`). Odchozí zprávy a rozhodnutí
     * o návrzích se řídí hodinami databáze (#756 A5).
     */
    public static function skewed(string $database, string $php): void
    {
        self::at($database);
        $now = CarbonImmutable::parse($php, 'Europe/Prague');
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);
    }

    /**
     * Zákazník, který napsal kanálem `$channel`; vrátí místnost, jeho zprávu a člověka.
     *
     * @return array{room: string, input: string, person: string}
     */
    public static function customer(Company $company, string $channel = 'storefront', string $phone = '+420731000111'): array
    {
        $person = People::create($company, 'Jan Novák', $phone);
        $message = match ($channel) {
            'storefront' => new IncomingMessage('storefront', 'storefront', (string) Str::uuid7(), 'Kolik stojí podlaha?', senderPersonId: $person),
            'email' => new IncomingMessage('email', 'postmark', (string) Str::uuid7(), 'Kolik stojí podlaha?', senderPersonId: $person),
            default => new IncomingMessage($channel, 'telnyx', (string) Str::uuid7(), 'Kolik stojí podlaha?', senderAddress: $phone),
        };
        $received = Rooms::receive($company, $message);

        return ['room' => (string) $received->roomId, 'input' => (string) $received->messageId, 'person' => $received->senderPersonId ?? $person];
    }

    /** Hodiny databáze v testu běží dál od zmrazených: dosavadní zprávy zákazníka dostanou čas scény, před souhlasem řemeslníka. */
    public static function backdateCustomerMessages(string $roomId, string $at): void
    {
        DB::connection(Connections::OWNER)->table('room_messages')->where('room_id', $roomId)->where('direction', MessageDirection::Inbound->value)->update(['created_at' => $at]);
    }

    /**
     * Zákazník z `customer()` napíše znovu týmž kanálem; vrátí ID jeho zprávy.
     *
     * @param  array{room: string, input: string, person: string}  $customer
     */
    public static function write(Company $company, array $customer, string $channel = 'storefront'): string
    {
        $received = Rooms::receive($company, new IncomingMessage($channel, $channel, (string) Str::uuid7(), 'A ještě jedna věc.', senderPersonId: $customer['person']));

        return (string) $received->messageId;
    }

    /**
     * Odchozí zprávy místnosti od nejstarší; při zastavených hodinách databáze mají stejné `created_at`, rozhodne `id` jako v `RoomTimeline` (#756 A5).
     *
     * @return list<RoomMessage>
     */
    public static function outgoing(Company $company, string $roomId): array
    {
        return CompanyContext::run($company->id, fn () => array_values(RoomMessage::query()
            ->where('room_id', $roomId)->where('direction', 'outbound')->orderBy('created_at')->orderBy('id')->get()->all()));
    }

    /** Šablona `$template` vykreslená registrem, stejnou cestou jako v aplikaci. */
    public static function rendered(string $template, TemplateClaim ...$claims): RenderedTemplate
    {
        return app(MessageTemplates::class)->render($template, ...$claims);
    }

    /**
     * Zpráva parťáka zákazníkovi přes jedinou hranici odchozích zpráv. Modul šablony bez tvrzení
     * (`new HandoffTemplate`) se vykreslí jako v registru, ať ho testy hranic nemusí registrovat.
     */
    public static function send(Company $company, string $roomId, MessageTemplate|RenderedTemplate|ApprovedReply $content, InitiatedBy $initiatedBy, ?string $replyTo = null, ?string $key = null): Result
    {
        $content = $content instanceof MessageTemplate ? new MessageTemplates([$content])->render($content->name()) : $content;

        return app(CustomerOutbox::class)->send(Actor::assistant($company->id), $roomId, $content, $initiatedBy, $key ?? 'test:'.Str::uuid7(), $replyTo);
    }

    /** Zpráva, kterou parťák zákazníkovi (nový zákazník, kanál `$channel`) sám zahajuje. */
    public static function initiated(Company $company, string $channel = 'sms'): RoomMessage
    {
        $customer = self::customer($company, $channel);

        return self::queued($company, self::send($company, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant));
    }

    /**
     * Připomínka termínu (modul Appointments) k termínu v pondělí 9. 11. 2026 v 9:00 s lhůtou na
     * potvrzení `$validUntil` (čas firmy): okno i o víkendu, platnost do lhůty.
     */
    public static function appointmentReminder(string $validUntil): RenderedTemplate
    {
        $start = CarbonImmutable::parse('2026-11-09 09:00', 'Europe/Prague');

        return self::rendered(AppointmentReminder::NAME, AppointmentTime::in(Timezone::fromName('Europe/Prague'), $start, CarbonImmutable::parse($validUntil, 'Europe/Prague')));
    }

    /** Okamžik v UTC na minuty (`2026-11-04 07:00`), ať jdou časy porovnat čitelně. */
    public static function zulu(?DateTimeInterface $at): ?string
    {
        return $at === null ? null : CarbonImmutable::instance($at)->utc()->format('Y-m-d H:i');
    }

    /** Jeden běh plánovače odchozích zpráv v čase firmy `$local`, když je zadaný. */
    public static function dispatch(?string $local = null): void
    {
        if ($local !== null) {
            self::at($local);
        }
        Artisan::call('outbound:dispatch');
    }

    /** Zařazená zpráva z výsledku odeslání. */
    public static function queued(Company $company, Result $result): RoomMessage
    {
        expect($result->ok())->toBeTrue((string) $result->reason);

        return self::message($company, CompanyActions::string($result->data['message_id'] ?? null, 'Zpráva se nezařadila.'));
    }

    /** Člověk místnosti. */
    public static function roomPerson(Company $company, string $roomId): ?string
    {
        $personId = CompanyContext::run($company->id, fn () => Room::query()->whereKey($roomId)->value('person_id'));

        return is_string($personId) ? $personId : null;
    }

    public static function message(Company $company, string $messageId): RoomMessage
    {
        return CompanyContext::run($company->id, fn () => RoomMessage::query()->findOrFail($messageId));
    }

    /**
     * Řemeslník nastaví okno, kdy parťák smí zákazníkům sám psát. Okno je dohoda (#260) a dohoda platí od zápisu;
     * zápis proto proběhne na začátku roku 2026, ať okno platí i v čase, kam test hodiny posune (i dozadu).
     * Hodiny databáze zápis nepotřebuje, platnost dohody počítá z hodin PHP.
     * Past: test, který posune hodiny před {@see self::WINDOW_FROM} (plus sekundu za každé okno), dostane tiše výchozí
     * okno, protože dohoda ještě neplatí. Takový test pomocník nepodporuje; zápis změny okna pak patří přímo do testu.
     *
     * @param  array<mixed>  $week
     */
    public static function window(Company $company, array $week, ?Actor $actor = null): Result
    {
        $carbon = Carbon::getTestNow();
        $immutable = CarbonImmutable::getTestNow();
        $at = CarbonImmutable::parse(self::WINDOW_FROM)->addSeconds(++self::$windows);
        Carbon::setTestNow($at);
        CarbonImmutable::setTestNow($at);
        try {
            return CompanyActions::run($company, new SetInitiationWindow($week), actor: $actor ?? self::tradesman($company));
        } finally {
            Carbon::setTestNow($carbon);
            CarbonImmutable::setTestNow($immutable);
        }
    }

    /** Řemeslník ťukne „Vrátit“. */
    public static function undo(Company $company, string $messageId, ?Actor $actor = null): Result
    {
        return CompanyActions::run($company, new UndoMessage($messageId), actor: $actor ?? self::tradesman($company));
    }

    /** Řemeslník firmy (člen s přijatým členstvím) jako aktér. */
    public static function tradesman(Company $company): Actor
    {
        return Actor::tradesman($company->id, Proposals::tradesman($company));
    }

    /**
     * SMS, které fake ovladač portu SMS „odeslal“.
     *
     * @return list<array{phone: string, text: string}>
     */
    public static function sms(): array
    {
        return app(FakeSmsSender::class)->sent();
    }

    public static function silent(Company $company, string $personId): void
    {
        CompanyActions::run($company, new SetReplyMode($personId, ReplyMode::Silent));
    }

    /**
     * Kroky deníku firmy od nejstaršího.
     *
     * @return list<AssistantStep>
     */
    public static function steps(Company $company): array
    {
        return CompanyContext::run($company->id, fn () => array_values(AssistantStep::query()->orderBy('created_at')->get()->all()));
    }

    /**
     * Návrhy firmy od nejstaršího.
     *
     * @return list<Proposal>
     */
    public static function proposals(Company $company): array
    {
        return CompanyContext::run($company->id, fn () => array_values(Proposal::query()->orderBy('created_at')->get()->all()));
    }
}
