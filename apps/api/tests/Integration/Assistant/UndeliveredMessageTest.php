<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Context\Dossier\OpenItems\Undelivered\UndeliveredItems;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanStops;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\CustomerCard\CustomerCard;
use App\Domain\Assistant\Tools\ReplyCustomer\Unsent\UnsentReplyNotice;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\WriteCustomer\Opening\OpeningCheck;
use App\Domain\Assistant\Tools\WriteCustomer\OwnTextAgreement;
use App\Domain\Assistant\Tools\WriteCustomer\Resend\UndeliveredResend;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Company\Company;
use App\Domain\Events\CueSubject;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\FirstContact\FirstContact;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Nedoručená zpráva zákazníkovi (#1592, story #37 UC-6) bez karty: změna stavu na `failed` budí myšlení nad místností
 * pro všechny kanály (podnět hlídá `CueingEventsTest`), složka nese, co nedošlo, proč a kudy jde člověku napsat, a Bára
 * zprávu pošle jiným kanálem stejnou cestou jako každou svou (`write_customer` s `channel`: dohody, strop, tiché hodiny,
 * kontrola tvrzení beze změny). Zakladatel 11. 12. 2026: „vzdy poslat na kontakt to nedava smysl jinak.“ Co s nedoručenou
 * udělá (jiný kanál, oznámení řemeslníkovi, otázka na kontakt), rozhodne model; kód nevybírá. Model je slepý fake.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | SMS nedošla (`undeliverable`), člověk má i e-mail | `open_items.undelivered_message`: kanál, čas, důvod, autor, text, `reachable_channels` se SMS i e-mailem |
 * | nedošla zpráva řemeslníka (Píšu sám) | `author: tradesman` |
 * | nedošla zpráva s odkazem do portálu | `link: portal` |
 * | o nedoručené odpovědi už řemeslník dostal oznámení „nedošla“ (`UnsentReplyNotice`) | `tradesman_notified: true`; stažené oznámení se nepočítá |
 * | po nedoručené odešla nebo čeká jiná zpráva | ve složce nic (novější ji překryla) |
 * | po nedoručené jen vrácená nebo stažená zpráva | nedoručená ve složce zůstane |
 * | nedoručená starší 14 dní | ve složce nic |
 * | SMS i nový pokus e-mailem nedošly | obě, od nejstarší |
 * | Hlídač: `write_customer` s `channel` email | zpráva po kontrole odejde e-mailem s původem `assistant`, nedoručená zůstane `failed` a ze složky zmizí |
 * | Hlídač: kanál, kterým teď nedojde (e-mail bez adresy) | odmítnutí s důvodem z `ChannelWish` a `OTHER_CHANNEL`, bez kontroly, nic neodejde |
 * | Hlídač: kanál, kterým teď nedojde (testovací e-mail nedoručí) | odmítnutí s důvodem z `ChannelWish` a `OTHER_CHANNEL`, bez kontroly, nic neodejde |
 * | Hlídač: kanál z volání u zákazníka „mluvím jen já“ | odmítnutí pojistky, bez kontroly, nic neodejde |
 * | Hlídač: SMS s představením už došla, e-mail ještě ne, `channel` email | první volání dostane větu o představení pro e-mail (`OpeningCheck`), po přepsání zpráva e-mailem |
 * | řemeslník: „pošli jí to e-mailem“, SMS s představením už jí došla, e-mail ještě ne | první volání dostane větu o představení pro e-mail (`OpeningCheck`), po přepsání zpráva e-mailem s původem `tradesman`; když nedojde, je ve složce s `author: assistant` |
 * | řemeslník něco napsal, `resend` ve 21:00 | karta z téhož znění, nic neodejde: `resend` kontrolou nejde, pokyn nemá kdo posoudit (#2064) |
 * | řemeslník napsal jen „Díky.“, `resend` v okně zpráv nad denním stropem | odejde s původem `tradesman`; vlastní iniciativu tu nikdo nerozliší (TODO(#2064)) |
 * | Hlídač: `write_customer` s `resend` (ID ze složky) a `channel` email, dohoda „sama a dej vědět“ | tatáž zpráva e-mailem beze změny znění (text z volání se nebere), bez kontroly tvrzení, s jejím tématem; řemeslník dostane oznámení |
 * | nedoručená začínala oznámením AI | znovu se zařadí text bez něj; o oznámení v e-mailu rozhodne převzetí jednou |
 * | dohoda o zprávách „zeptej se“ / zákaz kontaktu | odmítnuto (`ASK_FIRST` / zákaz), nic neodejde |
 * | druhé `resend` téže zprávy (opakování čeká), opakování nedošlo ani e-mailem | odmítnuto, tatáž zpráva jinudy nejvýš jednou |
 * | zpráva doručená, neznámá, psaná řemeslníkem, s odkazem, týmž kanálem, bez kanálu | odmítnuto s důvodem, nic neodejde |
 *
 * „Teď“ je pondělí 9. 11. 2026, okno firmy je otevřené od rána.
 */

uses(CleanDatabase::class);

const UNDELIVERED_TEXT = 'Dobrý den, posílám znovu: pan Hájek potřebuje fotky koupelny.';

beforeEach(function () {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    Outbound::at('2026-11-09 10:00');
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/**
 * Firma se zákazníkem, který psal SMS; s `$email` má zapsaný i e-mail. Dohoda o zprávách je výchozí („sama a dej vědět“),
 * nebo úroveň `$level` pro celou firmu.
 *
 * @return array{0: Company, 1: array{room: string, input: string, person: string}}
 */
function undeliveredShop(bool $email = true, ?string $level = null): array
{
    $company = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($company, 'sms');
    if ($email) {
        People::run($company, new AddPersonIdentifier($customer['person'], 'email', 'jan.novak@example.cz'));
    }
    $level === null ? Rules::messagesDefault($company) : Rules::agree($company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => $level, 'area' => 'messages']);

    return [$company, $customer];
}

/** Zpráva Báry do místnosti `$room` ve stavu `$status` (doručenka `$reason`); vrátí její ID. */
function undeliveredMessage(Company $company, string $room, OutboundStatus $status = OutboundStatus::Failed, ?string $reason = 'undeliverable', string $channel = 'sms'): string
{
    $message = Outbound::queued($company, Outbound::send($company, $room, new ReminderTemplate, InitiatedBy::Assistant));
    Dossiers::patchMessage($message->id, ['status' => $status->value, 'status_reason' => $reason, 'channel' => $channel]);

    return $message->id;
}

/** @return list<array<string, mixed>> nedoručené zprávy ve složce místnosti */
function undeliveredItems(Company $company, string $room): array
{
    return Dossiers::of($company, CueSubject::ROOM, $room)['open_items'][UndeliveredItems::NAME] ?? [];
}

/** Myslící tah nad místností `$room` s odpověďmi `$replies`; vrátí model. @param list<Reply> $replies */
function undeliveredThought(Company $company, string $room, array $replies): FakeModel
{
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    $model = FakeModel::swap($replies);
    // Složka tahu se skládá k jeho začátku: tah začne v čase testu, ne databáze.
    Turns::repairInserts();
    Turns::startAt(CarbonImmutable::now());
    Turns::run($company, $room, AssistantMode::Watcher);

    return $model;
}

/** @param array<string, mixed> $input */
function undeliveredWrite(array $input = []): Reply
{
    return Reply::withToolCall(WriteCustomerTool::NAME, ['text' => UNDELIVERED_TEXT, 'topic' => 'messages', 'channel' => 'email', ...$input], id: 'call_write');
}

/** `write_customer`, které pošle nedoručenou zprávu `$message` znovu; `text` z volání se nebere. @param array<string, mixed> $input */
function undeliveredResend(string $message, array $input = []): Reply
{
    $call = ['resend' => $message, 'channel' => 'email', 'topic' => 'messages', 'text' => 'Potvrzuji termín: ve čtvrtek v 10:00 přijde pan Hájek.', ...$input];

    return Reply::withToolCall(WriteCustomerTool::NAME, array_filter($call, fn (mixed $value) => $value !== null), id: 'call_resend');
}

/** Kolik kontrolních volání zahajované zprávy tah udělal. */
function undeliveredChecks(FakeModel $model): int
{
    return count(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === InitiatedMessageCheck::NAME));
}

/** @return list<RoomMessage> odchozí zprávy místnosti bez šablony */
function undeliveredOwn(Company $company, string $room): array
{
    return array_values(array_filter(Outbound::outgoing($company, $room), fn (RoomMessage $message) => $message->template === null));
}

/** Do místnosti `$room` už došla SMS s představením a pak jedna SMS nedošla; vrátí ID nedoručené. */
function undeliveredAfterOpening(Company $company, string $room): string
{
    Outbound::send($company, $room, new ReminderTemplate, InitiatedBy::Assistant);
    Outbound::dispatch('2026-11-09 10:05');

    return undeliveredMessage($company, $room);
}

it('SMS nedošla: složka nese kanál, čas, důvod, autora, text a kanály, kterými jde člověku teď napsat', function () {
    [$company, $customer] = undeliveredShop();
    $failed = undeliveredMessage($company, $customer['room']);

    $items = undeliveredItems($company, $customer['room']);

    expect($items)->toHaveCount(1)
        ->and($items[0])->toMatchArray([
            'person_id' => $customer['person'],
            'channel' => 'sms',
            'sent_at' => '2026-11-09T10:00:00+01:00',
            'reason' => 'undeliverable',
            'author' => 'assistant',
            'body' => Outbound::message($company, $failed)->body,
        ])
        ->and($items[0])->not->toHaveKeys(['link', 'tradesman_notified', 'initiated_by'])
        ->and($items[0]['reachable_channels'])->toEqualCanonicalizing(['sms', 'email']);
});

it('nedošla zpráva, kterou řemeslník psal sám: autor je řemeslník, ne původ', function () {
    [$company, $customer] = undeliveredShop();
    $failed = undeliveredMessage($company, $customer['room']);
    Dossiers::patchMessage($failed, ['author_kind' => 'tradesman']);

    expect(undeliveredItems($company, $customer['room'])[0]['author'])->toBe('tradesman');
});

it('nedošla zpráva s odkazem do portálu: složka nese druh odkazu', function () {
    [$company, $customer] = undeliveredShop();
    $failed = undeliveredMessage($company, $customer['room']);
    Dossiers::patchMessage($failed, ['link_kind' => 'portal', 'link_ref' => (string) Str::uuid7()]);

    expect(undeliveredItems($company, $customer['room'])[0]['link'])->toBe('portal');
});

it('o nedoručené odpovědi už řemeslník ví z oznámení „nedošla“: tradesman_notified; stažené oznámení se nepočítá', function (string $status, bool $notified) {
    [$company, $customer] = undeliveredShop();
    $failed = undeliveredMessage($company, $customer['room']);
    Dossiers::patchMessage($failed, ['idempotency_key' => 'turn:reply:1:0']);
    $notice = Proposals::id(Proposals::raise($company, NoticeType::NAME, ['text' => 'Zákazníkovi nakonec nedošla moje odpověď.'], $customer['room'], UnsentReplyNotice::key('turn:reply:1:0')));
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $notice)->update(['status' => $status]);

    expect(undeliveredItems($company, $customer['room'])[0]['tradesman_notified'] ?? false)->toBe($notified);
})->with([
    'oznámení platí' => ['pending', true],
    'oznámení stažené' => ['withdrawn', false],
]);

it('nedoručenou překryje jen zpráva, která odešla nebo čeká; vrácená ani stažená ne', function (OutboundStatus $later, bool $stays) {
    [$company, $customer] = undeliveredShop();
    undeliveredMessage($company, $customer['room']);
    undeliveredMessage($company, $customer['room'], $later, null);

    expect(undeliveredItems($company, $customer['room']))->toHaveCount($stays ? 1 : 0);
})->with([
    'odeslaná' => [OutboundStatus::Sent, false],
    'čekající ve frontě' => [OutboundStatus::Queued, false],
    'nejistá' => [OutboundStatus::Unknown, false],
    'vrácená řemeslníkem' => [OutboundStatus::Undone, true],
    'stažená dispečerem' => [OutboundStatus::Withdrawn, true],
]);

it('zpráva, která odešla před nedoručenou, ji nepřekryje', function () {
    [$company, $customer] = undeliveredShop();
    undeliveredMessage($company, $customer['room'], OutboundStatus::Sent, null);
    undeliveredMessage($company, $customer['room']);

    expect(undeliveredItems($company, $customer['room']))->toHaveCount(1);
});

it('nedoručená starší 14 dní ve složce není', function () {
    [$company, $customer] = undeliveredShop();
    $old = undeliveredMessage($company, $customer['room']);
    Dossiers::patchMessage($old, ['created_at' => '2026-10-26 08:59:00+00']);

    expect(undeliveredItems($company, $customer['room']))->toBe([]);
});

it('SMS i nový pokus e-mailem nedošly: ve složce jsou obě, od nejstarší', function () {
    [$company, $customer] = undeliveredShop();
    undeliveredMessage($company, $customer['room']);
    undeliveredMessage($company, $customer['room'], reason: 'email_bounced', channel: 'email');

    expect(array_map(fn (array $item) => [$item['channel'], $item['reason']], undeliveredItems($company, $customer['room'])))
        ->toBe([['sms', 'undeliverable'], ['email', 'email_bounced']]);
});

it('Hlídač pošle nedoručenou znovu e-mailem jako každou svou zprávu: po kontrole, s původem assistant; stará zůstane nedoručená', function () {
    [$company, $customer] = undeliveredShop();
    $failed = undeliveredMessage($company, $customer['room']);

    $model = undeliveredThought($company, $customer['room'], [undeliveredWrite(), ReplyTurns::checkPasses()]);
    $own = undeliveredOwn($company, $customer['room']);

    expect($own)->toHaveCount(1)
        ->and($own[0])->channel->toBe('email')->initiated_by->toBe(InitiatedBy::Assistant)->body->toBe(UNDELIVERED_TEXT)
        ->and(undeliveredChecks($model))->toBe(1)
        ->and(Outbound::message($company, $failed)->status)->toBe(OutboundStatus::Failed)
        ->and(undeliveredItems($company, $customer['room']))->toBe([]);
});

it('Hlídač chce kanál, kterým teď nedojde: odmítnutí s důvodem a co dál, bez kontroly, nic neodejde', function () {
    [$company, $customer] = undeliveredShop(email: false);
    undeliveredMessage($company, $customer['room']);
    // Testovací e-mail doručí komukoli; bez adresy tudy zpráva nedojde jako u skutečného (#1926).
    TestTransport::$reaches = false;

    $model = undeliveredThought($company, $customer['room'], [undeliveredWrite(), ReplyTurns::silent()]);
    [[$refusal, $isError]] = ReplyTurns::results($model);

    expect($refusal)->toStartWith('E-mailem teď zpráva nedojde')
        ->toEndWith('Nic neodešlo. Jde to jen: SMS. '.WriteCustomerTool::OTHER_CHANNEL)
        ->and($isError)->toBeTrue()
        ->and(undeliveredChecks($model))->toBe(0)
        ->and(undeliveredOwn($company, $customer['room']))->toBe([]);
});

it('Hlídač: kanál z volání pojistky neobejde, zákazníkovi „mluvím jen já“ nic neodejde', function () {
    [$company, $customer] = undeliveredShop();
    undeliveredMessage($company, $customer['room']);
    Outbound::silent($company, $customer['person']);

    $model = undeliveredThought($company, $customer['room'], [undeliveredWrite(), ReplyTurns::silent()]);
    [[, $isError]] = ReplyTurns::results($model);

    expect($isError)->toBeTrue()
        ->and(undeliveredChecks($model))->toBe(0)
        ->and(undeliveredOwn($company, $customer['room']))->toBe([]);
});

it('Hlídač: SMS s představením už došla, e-mailem ještě nic: věta o představení pro e-mail, po přepsání odejde', function () {
    [$company, $customer] = undeliveredShop();
    undeliveredAfterOpening($company, $customer['room']);

    $model = undeliveredThought($company, $customer['room'], [
        undeliveredWrite(), undeliveredWrite(['text' => 'Posílám znovu: pan Hájek potřebuje fotky koupelny.']), ReplyTurns::checkPasses(),
    ]);
    $results = ReplyTurns::results($model);
    $own = undeliveredOwn($company, $customer['room']);

    expect($results[0][0])->toStartWith(Str::before(OpeningCheck::TEXT, '%s').$customer['room'].' začne představení. Před tvoji odpověď')
        ->and($results[0][1])->toBeTrue()
        ->and(undeliveredChecks($model))->toBe(1)
        ->and($own)->toHaveCount(1)
        ->and($own[0])->channel->toBe('email')->body->toEndWith('Posílám znovu: pan Hájek potřebuje fotky koupelny.');
});

it('řemeslník: „pošli jí to e-mailem“: představení podle e-mailu, kudy zpráva odejde, pak e-mailem s jeho původem', function () {
    TradesmanTurns::install();
    $scene = Appointments::scene();
    Rules::messagesDefault($scene->company);
    $person = People::create($scene->company, 'Jana Nováková', '+420777555444');
    $room = (string) Rooms::sms($scene->company, '+420777555444', 'Dobrý den, kdy se můžete podívat?')->roomId;
    People::run($scene->company, new AddPersonIdentifier($person, 'email', 'jana.novakova@example.cz'));
    // SMS s představením už jí došla; e-mailem jí Bára ještě nic neposlala, takže ho zpráva e-mailem začne.
    undeliveredAfterOpening($scene->company, $room);

    $model = TradesmanTurns::ask($scene, 'Novákové nedošla SMS, pošli jí to e-mailem.', [
        fn (Prompt $prompt): Reply => undeliveredWrite(['name' => 'Jana Nováková']),
        fn (Prompt $prompt): Reply => Reply::withToolCall(WriteCustomerTool::NAME, ['name' => 'Jana Nováková', 'text' => 'Posílám znovu: pan Hájek potřebuje fotky koupelny.', 'topic' => 'messages', 'channel' => 'email'], id: 'call_again'),
        ReplyTurns::checkPasses(), Reply::withText('Poslala jsem jí to e-mailem.'),
    ]);
    $results = ReplyTurns::results($model);
    $own = undeliveredOwn($scene->company, $room);

    expect($results[0][0])->toStartWith(Str::before(OpeningCheck::TEXT, '%s').$room.' začne představení. Před tvoji odpověď')
        ->and($results[1])->toBe([TradesmanWriting::SENT.CustomerCard::recipientNamed('Jana Nováková'), false])
        ->and($own)->toHaveCount(1)
        ->and($own[0])->channel->toBe('email')->initiated_by->toBe(InitiatedBy::Tradesman)->body->toBe('Posílám znovu: pan Hájek potřebuje fotky koupelny.');

    // Zpráva na jeho pokyn je Bářina: když nedojde, složka ji neoznačí jako „Píšu sám“.
    Dossiers::patchMessage($own[0]->id, ['status' => OutboundStatus::Failed->value, 'status_reason' => 'email_bounced']);
    expect(array_map(fn (array $item) => [$item['channel'], $item['author']], undeliveredItems($scene->company, $room)))->toBe([['sms', 'assistant'], ['email', 'assistant']]);
});

it('řemeslník ve 21:00: resend mimo okno zpráv jde ke schválení, nic neodejde (pokyn nemá kdo posoudit, #2064)', function () {
    TradesmanTurns::install();
    $scene = Appointments::scene();
    Rules::messagesDefault($scene->company);
    $person = People::create($scene->company, 'Jana Nováková', '+420777555444');
    $room = (string) Rooms::sms($scene->company, '+420777555444', 'Dobrý den, kdy se můžete podívat?')->roomId;
    People::run($scene->company, new AddPersonIdentifier($person, 'email', 'jana.novakova@example.cz'));
    $failed = undeliveredMessage($scene->company, $room);
    BlindFake::knows($failed, 'nedoručená zpráva z přípravy testu');
    Outbound::at('2026-11-09 21:00');

    $model = TradesmanTurns::ask($scene, 'Novákové nedošla SMS.', [
        undeliveredResend($failed, ['name' => 'Jana Nováková']),
        Reply::withText('Připravila jsem jí to e-mailem, odejde, až to potvrdíš.'),
    ]);

    expect(ReplyTurns::results($model)[0])->toBe([CustomerCard::PENDING.CustomerCard::recipientNamed('Jana Nováková'), false])
        ->and(array_filter(undeliveredOwn($scene->company, $room), fn (RoomMessage $message) => $message->channel === 'email'))->toBe([])
        ->and(Outbound::proposals($scene->company))->toHaveCount(1);
});

it('řemeslník napsal jen „Díky.“, v okně zpráv nad denním stropem: resend odejde jako na jeho pokyn (dnešní chování, TODO(#2064))', function () {
    TradesmanTurns::install();
    $scene = Appointments::scene();
    Rules::messagesDefault($scene->company);
    $person = People::create($scene->company, 'Jana Nováková', '+420777555444');
    $room = (string) Rooms::sms($scene->company, '+420777555444', 'Dobrý den, kdy se můžete podívat?')->roomId;
    People::run($scene->company, new AddPersonIdentifier($person, 'email', 'jana.novakova@example.cz'));
    foreach (range(1, 3) as $n) {
        $sent = Outbound::queued($scene->company, Outbound::send($scene->company, $room, new ReminderTemplate, InitiatedBy::Assistant));
        Outbound::dispatch("2026-11-09 10:0{$n}");
        // Jiné znění než nedoručená zpráva: tatáž zpráva jinudy smí nejvýš jednou.
        Dossiers::patchMessage($sent->id, ['body' => "Připomínka č. {$n}."]);
    }
    Outbound::at('2026-11-09 10:10');
    $failed = Outbound::queued($scene->company, Outbound::send($scene->company, $room, new ReminderTemplate, InitiatedBy::Tradesman))->id;
    Dossiers::patchMessage($failed, ['status' => OutboundStatus::Failed->value, 'status_reason' => 'undeliverable', 'channel' => 'sms']);
    BlindFake::knows($failed, 'nedoručená zpráva z přípravy testu');
    Outbound::at('2026-11-09 11:00');
    expect(CompanyContext::run($scene->company->id, fn () => app(TradesmanStops::class)->ownInitiative($room)))->toBe(TradesmanStops::CAP);

    $model = TradesmanTurns::ask($scene, 'Díky.', [undeliveredResend($failed, ['name' => 'Jana Nováková']), Reply::withText('Poslala jsem jí to e-mailem.')]);
    $emails = array_values(array_filter(undeliveredOwn($scene->company, $room), fn (RoomMessage $message) => $message->channel === 'email'));

    expect(ReplyTurns::results($model)[0])->toBe([TradesmanWriting::SENT.CustomerCard::recipientNamed('Jana Nováková'), false])
        ->and($emails)->toHaveCount(1)
        ->and($emails[0]->initiated_by)->toBe(InitiatedBy::Tradesman);
});

it('Hlídač pošle tutéž zprávu e-mailem: znění beze změny, text z volání se nebere, bez kontroly; řemeslník dostane oznámení', function () {
    [$company, $customer] = undeliveredShop();
    $failed = undeliveredMessage($company, $customer['room']);

    // Téma i znění jsou zprávy, ne volání: s tématem termínů z volání by dohoda „zeptej se“ zprávu zastavila.
    $model = undeliveredThought($company, $customer['room'], [undeliveredResend($failed, ['topic' => 'appointments'])]);
    $own = undeliveredOwn($company, $customer['room']);

    expect($own)->toHaveCount(1)
        ->and($own[0])->channel->toBe('email')->initiated_by->toBe(InitiatedBy::Assistant)->body->toBe('Připomínám nabídku na podlahu.')->topic->toBe('messages')
        ->and(undeliveredChecks($model))->toBe(0)
        ->and(array_map(fn ($card) => $card->type, Outbound::proposals($company)))->toBe([NoticeType::NAME])
        ->and(Outbound::message($company, $failed)->status)->toBe(OutboundStatus::Failed)
        ->and(undeliveredItems($company, $customer['room']))->toBe([]);
});

it('nedoručená začínala oznámením AI: znovu se zařadí text bez něj, e-mail ho při odeslání dostane jednou', function () {
    [$company, $customer] = undeliveredShop();
    $failed = undeliveredMessage($company, $customer['room']);
    $opening = CompanyContext::run($company->id, fn () => app(FirstContact::class)->disclosure(Outbound::message($company, $failed)));
    Dossiers::patchMessage($failed, ['ai_disclosure' => true, 'body' => "{$opening} Připomínám nabídku na podlahu."]);

    undeliveredThought($company, $customer['room'], [undeliveredResend($failed)]);
    $queued = undeliveredOwn($company, $customer['room'])[0]->body;
    Outbound::dispatch('2026-11-09 10:10');

    expect($queued)->toBe('Připomínám nabídku na podlahu.')
        ->and(undeliveredOwn($company, $customer['room'])[0]->body)->toBe("{$opening} Připomínám nabídku na podlahu.");
});

it('co smí sama, řídí dohoda a pojistky: „zeptej se“ i zákaz kontaktu odmítnou, nic neodejde', function (?string $level, bool $refused, string $text) {
    [$company, $customer] = undeliveredShop(level: $level);
    $failed = undeliveredMessage($company, $customer['room']);
    if ($refused) {
        CompanyActions::run($company, new SetContactRefusal($customer['person'], true));
    }

    $model = undeliveredThought($company, $customer['room'], [undeliveredResend($failed), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0])->toBe([$text, true])
        ->and(undeliveredOwn($company, $customer['room']))->toBe([])
        ->and(Outbound::proposals($company))->toBe([]);
})->with([
    'dohoda „zeptej se“' => ['ask', false, OwnTextAgreement::ASK_FIRST],
    'zákaz kontaktu' => [null, true, TemplateGuards::REFUSED],
]);

it('tatáž zpráva jinudy nejvýš jednou: druhé resend odmítne, i když opakování e-mailem nedošlo', function () {
    [$company, $customer] = undeliveredShop();
    $failed = undeliveredMessage($company, $customer['room']);
    undeliveredThought($company, $customer['room'], [undeliveredResend($failed)]);
    $copy = undeliveredOwn($company, $customer['room'])[0]->id;

    $waiting = undeliveredThought($company, $customer['room'], [undeliveredResend(Rules::refused($failed)), ReplyTurns::silent()]);
    Dossiers::patchMessage($copy, ['status' => OutboundStatus::Failed->value, 'status_reason' => 'email_bounced']);
    $again = undeliveredThought($company, $customer['room'], [undeliveredResend($failed), undeliveredResend($copy, ['channel' => 'sms']), ReplyTurns::silent()]);

    expect(ReplyTurns::results($waiting)[0])->toBe([UndeliveredResend::NOT_UNDELIVERED, true])
        ->and(array_slice(ReplyTurns::results($again), 0, 2))->toBe([[UndeliveredResend::NOT_RESENDABLE, true], [UndeliveredResend::NOT_RESENDABLE, true]])
        ->and(undeliveredOwn($company, $customer['room']))->toHaveCount(1);
});

it('znovu jen nedoručenou zprávu Báry bez odkazu jiným kanálem: jinak odmítnutí s důvodem, nic neodejde', function (Closure $change, array $input, string $text) {
    [$company, $customer] = undeliveredShop();
    $failed = undeliveredMessage($company, $customer['room']);
    $input = [...$input, ...($change($failed) ?? [])];

    $model = undeliveredThought($company, $customer['room'], [undeliveredResend(Rules::refused($failed), $input), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0])->toBe([$text, true])
        ->and(undeliveredChecks($model))->toBe(0)
        ->and(undeliveredOwn($company, $customer['room']))->toBe([]);
})->with([
    'doručená' => [fn (string $id) => Dossiers::patchMessage($id, ['status' => OutboundStatus::Sent->value, 'status_reason' => null]), [], UndeliveredResend::NOT_UNDELIVERED],
    'neznámá' => [fn () => ['resend' => Rules::refused((string) Str::uuid7())], [], UndeliveredResend::NOT_UNDELIVERED],
    'psal ji řemeslník' => [fn (string $id) => Dossiers::patchMessage($id, ['author_kind' => 'tradesman']), [], UndeliveredResend::NOT_RESENDABLE],
    's odkazem' => [fn (string $id) => Dossiers::patchMessage($id, ['link_kind' => 'portal', 'link_ref' => (string) Str::uuid7()]), [], UndeliveredResend::NOT_RESENDABLE],
    'týmž kanálem' => [fn () => null, ['channel' => 'sms'], UndeliveredResend::OTHER_CHANNEL],
    'bez kanálu' => [fn () => null, ['channel' => null], UndeliveredResend::OTHER_CHANNEL],
    'kanálem, kterým teď nedojde' => [function () {
        TestTransport::$reaches = false;
    }, [], 'E-mailem teď zpráva nedojde: buď na to není zapsaný kontakt, nebo tudy zprávy neodcházejí. Nic neodešlo. Jde to jen: SMS. '.WriteCustomerTool::OTHER_CHANNEL],
]);
