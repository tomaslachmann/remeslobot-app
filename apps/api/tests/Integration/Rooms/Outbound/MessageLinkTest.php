<?php

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\TurnContext;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Messages\PortalMessageLink;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\Channels\Storefront\StorefrontMessages;
use App\Domain\Rooms\Channels\Storefront\StorefrontReplies;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Dispatch\Dispatcher;
use App\Domain\Rooms\Outbound\Links\MessageLinkRef;
use App\Domain\Rooms\Outbound\Links\MessageLinks;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Outbound\PortalLinkTemplate;
use Tests\Support\Proposals;

/*
 * Odkaz do portálu ve zprávě bez tokenu v uložených datech (#277, #1530, dodatek ADR 0047). Zpráva nese druh a záznam
 * odkazu (`link_kind`, `link_ref`) a text jen zástupné místo; adresu s tokenem odvozeným z ID odkazu složí až odeslání
 * kanálem a výloha zákazníka. Šev: hranice odchozích zpráv, dispečer s fake SMS, výloha, API mobilu a kontext modelu.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zpráva s odkazem kanálem SMS | řádek nese zástupné místo a odkaz; SMS dostane adresu na jeho místě (délka SMS se počítá s ní) a adresa portál otevře |
 * | celá cesta (zařazení, odeslání, deník, výloha) | token není v žádném sloupci databáze (záznam příkazu, události, deník, `model_calls`, `assistant_tool_records`…) ani v logu |
 * | výloha | zákazník relace dostane adresu; API mobilu a kontext modelu jen zástupné místo |
 * | zástupné místo ve zprávě bez odkazu (napsal ho model nebo zákazník) | nerozvine se: rozvíjí se jen podle odkazu v řádku |
 * | šablona s odkazem bez odkazu, odkaz jiného druhu, šablona bez odkazu s odkazem | chyba v kódu |
 * | vydání pod týmž klíčem znovu | týž odkaz, druhý nevznikne |
 * | vlastní klíč `PORTAL_LINK_KEY` | token jiný než z APP_KEY; krátký klíč je chyba |
 * | náhodný odkaz z `PortalLinks::issue()` | platí dál (`PortalLinkTest`) |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    Proposals::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    app()->tag([PortalLinkTemplate::class], RoomsServiceProvider::TEMPLATES);
    Queue::fake([FillAccountGender::class, FillAccountNameForms::class]);
    Outbound::at('2026-11-03 10:00');
});
afterEach(fn () => Outbound::resetClock());

/**
 * Řemeslník pošle zákazníkovi místnosti `$room` (člověk `$person`) zprávu s odkazem do portálu nové zakázky kanálem
 * `$channel`; vrátí zařazenou zprávu.
 */
function linkMessage(Company $company, string $room, string $person, string $channel): RoomMessage
{
    $actor = Outbound::tradesman($company);
    $job = Jobs::create($company, $person);
    $link = app(PortalLinks::class)->issueLinked($actor, $job, $person, "test:{$room}:link");
    $content = app(MessageTemplates::class)->renderLinked(PortalLinkTemplate::NAME, new MessageLinkRef(PortalMessageLink::NAME, $link));

    return Outbound::queued($company, app(CustomerOutbox::class)->send($actor, $room, $content, InitiatedBy::Tradesman, "test:{$room}:message", via: $channel, reachableOnly: true));
}

/** Token z adresy odkazu do portálu v textu `$text`. */
function linkToken(string $text): string
{
    return (string) Str::of($text)->match('#/p/([A-Za-z0-9_-]+)#');
}

/**
 * Sloupce všech tabulek, ve kterých je řetězec `$needle` (vlastník databáze, bez RLS).
 *
 * @return list<string>
 */
function linkStoredIn(string $needle): array
{
    $db = DB::connection(Connections::OWNER);
    $columns = $db->select("select table_name, column_name from information_schema.columns where table_schema = 'public' and data_type in ('text', 'character varying', 'json', 'jsonb')");
    $found = [];
    foreach ($columns as $column) {
        $hit = $db->table($column->table_name)->whereRaw('"'.$column->column_name.'"::text like ?', ['%'.$needle.'%'])->exists();
        if ($hit) {
            $found[] = "{$column->table_name}.{$column->column_name}";
        }
    }

    return $found;
}

it('zpráva s odkazem nese v řádku jen zástupné místo; SMS dostane adresu, která portál otevře', function () {
    $company = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($company, 'sms');

    $queued = linkMessage($company, $customer['room'], $customer['person'], 'sms');
    Outbound::dispatch('2026-11-03 10:02');
    $sent = Outbound::message($company, $queued->id);
    $sms = Outbound::sms()[0]['text'] ?? '';
    $token = linkToken($sms);

    expect([$queued->body, $queued->link_kind, $queued->link_ref])->toBe(['Fakturu najdete tady: [odkaz do portálu]', 'portal', CompanyContext::run($company->id, fn () => DB::table('portal_links')->value('id'))])
        ->and($sent->body)->toEndWith(PortalMessageLink::PLACEHOLDER)
        // SMS je uložený text (s oznámením AI) s adresou místo zástupného místa: délku SMS počítá poskytovatel z ní.
        ->and($sms)->toBe(str_replace(PortalMessageLink::PLACEHOLDER, route('portal.show', ['token' => $token]), $sent->body))
        ->and(app(PortalLinks::class)->open($token)?->id)->toBe($queued->link_ref);
});

it('token není v databázi ani v logu po zařazení, odeslání, deníku a čtení výlohy', function () {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged) {
        $logged[] = $log->message.' '.json_encode($log->context);
    });
    $company = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($company, 'sms');

    linkMessage($company, $customer['room'], $customer['person'], 'sms');
    Outbound::dispatch('2026-11-03 10:02');
    app(EventConsumers::class)->run();
    $token = linkToken(Outbound::sms()[0]['text'] ?? '');

    // Kontrola, že čtení databáze vidí data firmy (bez ní by prázdný výsledek nic neříkal).
    expect(linkStoredIn(PortalMessageLink::PLACEHOLDER))->toContain('room_messages.body')
        ->and($token)->not->toBe('')
        ->and(linkStoredIn($token))->toBe([])
        ->and(array_filter($logged, fn (string $line) => str_contains($line, $token)))->toBe([]);
});

it('výloha: zákazník relace dostane adresu, mobil a kontext modelu jen zástupné místo', function () {
    ['token' => $apiToken, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    $company = Companies::find($companyId);
    $received = app(StorefrontMessages::class)->receive($company->id, 'relace-a', 'Pošlete mi fakturu.');
    $room = (string) $received->roomId;

    $message = linkMessage($company, $room, (string) $received->senderPersonId, 'storefront');
    app(Dispatcher::class)->dispatchQueued($company->id, $message->id);
    $storefront = app(StorefrontReplies::class)->since($company->id, 'relace-a', '0:0')['messages'][0]['text'] ?? '';
    // Další zpráva zákazníka: tah nad ní má odkaz v historii místnosti.
    app(StorefrontMessages::class)->receive($company->id, 'relace-a', 'Děkuji, otevřu to.');
    $mobile = $this->withToken($apiToken)->getJson("/api/companies/{$company->id}/rooms/{$room}/messages")->assertOk()->json('messages');
    $prompt = CompanyContext::run($company->id, function () use ($company, $room, $received) {
        $subject = app(TurnSubjects::class)->get(RoomTurnSubject::NAME);
        $inputs = $subject->inputs($room, app(TurnModes::class)->of(AssistantMode::Customer)->sources(), $received->messageId);
        $turn = new AssistantTurn((string) Str::uuid7(), $company->id, AssistantMode::Customer, RoomTurnSubject::NAME, $room, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());

        return print_r(app(TurnContext::class)->build($turn, $subject, $inputs), true);
    });
    $token = linkToken($storefront);

    expect($token)->not->toBe('')
        ->and(app(PortalLinks::class)->open($token)?->id)->toBe($message->link_ref)
        ->and(array_column($mobile, 'body'))->toContain($message->body)
        ->and(json_encode($mobile))->not->toContain($token)
        ->and($prompt)->toContain('Fakturu najdete')->toContain(PortalMessageLink::PLACEHOLDER)->not->toContain($token);
});

it('zástupné místo ve zprávě bez odkazu v řádku se nerozvine', function () {
    $company = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($company, 'sms');
    Outbound::send($company, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']);
    $plain = Outbound::outgoing($company, $customer['room'])[0];
    // Zástupné místo, které by napsal model nebo zákazník: řádek odkaz nenese.
    $plain->body = 'Tady: '.PortalMessageLink::PLACEHOLDER;

    expect(CompanyContext::run($company->id, fn () => app(MessageLinks::class)->expand($plain)))->toBe('Tady: [odkaz do portálu]');
});

it('šablona s odkazem jde vykreslit jen s odkazem svého druhu', function (string $case) {
    $other = new MessageLinkRef('other', (string) Str::uuid7());
    $portal = new MessageLinkRef(PortalMessageLink::NAME, (string) Str::uuid7());
    $render = match ($case) {
        'bez odkazu' => fn () => app(MessageTemplates::class)->render(PortalLinkTemplate::NAME),
        'odkaz jiného druhu' => fn () => app(MessageTemplates::class)->renderLinked(PortalLinkTemplate::NAME, $other),
        'šablona bez odkazu s odkazem' => fn () => new MessageTemplates([new HandoffTemplate])->renderLinked(HandoffTemplate::NAME, $portal),
    };

    expect($render)->toThrow(LogicException::class);
})->with(['bez odkazu', 'odkaz jiného druhu', 'šablona bez odkazu s odkazem']);

it('vydání odkazu pod týmž klíčem vrátí týž odkaz', function () {
    $company = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($company, 'sms');
    $job = Jobs::create($company, $customer['person']);
    $actor = Outbound::tradesman($company);
    $issue = fn () => app(PortalLinks::class)->issueLinked($actor, $job, $customer['person'], 'test:link');

    $first = $issue();

    expect($issue())->toBe($first)
        ->and(CompanyContext::run($company->id, fn () => DB::table('portal_links')->count()))->toBe(1);
});

it('vlastní klíč odkazů dá jiný token než klíč z APP_KEY; krátký klíč je chyba', function () {
    $id = (string) Str::uuid7();
    $derived = PortalLinks::url($id);

    config()->set('portal.link_key', str_repeat('k', 32));
    $own = PortalLinks::url($id);
    config()->set('portal.link_key', 'kratky');

    expect($own)->not->toBe($derived)
        ->and(linkToken($own))->toHaveLength(43)
        ->and(fn () => PortalLinks::url($id))->toThrow(LogicException::class);
});
