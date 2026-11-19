<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Replies\ReplyPendingTemplate;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Assistant\CardAnswers;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Podržovací šablona a předání zákazníkovi jen jednou (#1182, zkouška fáze 2 z 18. 11. 2026, zakladatel: „Založit
 * všechny“). Šev 3: tahy s fake modelem nad skutečným režimem zákazník a odchozími zprávami místnosti. Šablona
 * „ověřím a ozvu se“ neodejde, když zákazník na svou zprávu už reakci má (tah z karty bez nové zprávy); šablona
 * předání neodejde podruhé, dokud po ní nepřišla odpověď. Rozhoduje stav a původ odchozích zpráv, ne text.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    PriceList::acceptSignatures();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    GrantedAreas::install(false);
});

afterEach(fn () => Turns::repairInserts());

const WAITING_ONCE_PHONE = '+420777123456';

const WAITING_ONCE_PROMISE = 'Zeptám se řemeslníka a ozvu se vám.';

/** @return list<array{template: string|null, initiated_by: string, status: string}> odchozí zprávy místnosti od nejstarší */
function waitingOnceOutbound(Company $company, string $room): array
{
    return CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('room_id', $room)->where('direction', 'outbound')
        ->orderBy('created_at')->orderBy('id')->get(['template', 'initiated_by', 'status'])->map(fn (object $sent) => (array) $sent)->all());
}

/** @return list<string|null> šablony odchozích zpráv místnosti; odpověď Báry ani zpráva řemeslníka šablonu nemají */
function waitingOnceTemplates(Company $company, string $room): array
{
    return array_column(waitingOnceOutbound($company, $room), 'template');
}

/** Odpověď s cenou položky `$item` za `$quantity` m², která bez povolení oblasti jde na kartu. */
function waitingOncePriceCall(string $item, int $quantity, string $callId): Reply
{
    return ReplyTurns::call("Pokládka vinylu na {$quantity} m² vyjde {claim:1}.", [['kind' => 'price', 'price_item_id' => $item, 'quantity' => $quantity]], $callId);
}

/** Předání slevy tvrzením `handoff`: zákazník šablonu předání, řemeslník otázku. */
function waitingOnceHandoff(string $callId = 'call_reply'): Reply
{
    return ReplyTurns::call('Zeptám se.', [['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => 2000]], $callId);
}

/**
 * Tah z karty (#810): zákazník se zeptal, Bára se zeptala řemeslníka a v tomtéž tahu zákazníkovi odpověděla
 * odpovědí `$answer` (před kontrolou), řemeslník pak ťukl na možnost se slevou. `$meanwhile` proběhne před ťuknutím.
 * Navazující tah dá slevu na kartu; zákazník mezitím nic nenapsal. Vrátí místnost.
 */
function waitingOnceCardTurn(Company $company, Reply $answer, ?Closure $meanwhile = null): string
{
    // Konzumenti událostí začínají „od teď“ (`StartFrom::Now`): kurzor musí stát před odpovědí na kartu.
    app(EventConsumers::class)->run();
    $room = FollowUpTurns::room($company);
    FakeModel::swap([
        Reply::withToolCall(AskTradesmanTool::NAME, ['question' => CardAnswers::QUESTION, 'options' => [CardAnswers::OPTION, CardAnswers::PRICE], 'topic_kind' => 'other'], id: 'call_ask'),
        $answer,
        ReplyTurns::checkPasses(),
    ]);
    Turns::run($company, $room);
    $card = CompanyContext::run($company->id, fn () => Proposal::query()->where('subject_id', $room)->where('type', 'question')->firstOrFail()->id);
    if ($meanwhile !== null) {
        $meanwhile($room);
    }
    Proposals::answer($company, Proposals::tradesman($company), $card, ['option' => CardAnswers::PRICE]);
    Turns::drainEvents();
    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Řemeslník vám dá slevu 10 %.', [['kind' => 'relayed_discount']]), ReplyTurns::checkPasses()]);

    return $room;
}

it('tah z karty po Bářině „…ozvu se vám“: „ověřím a ozvu se“ neodejde, karta čeká, předání nevznikne', function () {
    $company = Companies::create('Hájek podlahy');

    $room = waitingOnceCardTurn($company, ReplyTurns::call(WAITING_ONCE_PROMISE, [], 'call_promise'));

    expect(FollowUpTurns::outbound($company, $room))->toBe([WAITING_ONCE_PROMISE])
        ->and(FollowUpTurns::cards($company))->toHaveCount(1)
        ->and(FollowUpTurns::cards($company)[0]->status)->toBe('pending')
        ->and(Turns::handoffs($company))->toBe([])
        ->and(array_column(FollowUpTurns::turns($company), 'state'))->toBe(['done']);
});

it('tah z karty po odpovědi, kterou řemeslník vrátil: zákazník nic nemá, „ověřím a ozvu se“ odejde', function () {
    $company = Companies::create('Hájek podlahy');
    $undone = fn (string $room) => DB::connection(Connections::OWNER)->table('room_messages')->where('room_id', $room)->where('direction', 'outbound')->update(['status' => 'undone']);

    $room = waitingOnceCardTurn($company, ReplyTurns::call(WAITING_ONCE_PROMISE, [], 'call_promise'), $undone);

    expect(FollowUpTurns::outbound($company, $room))->toBe([WAITING_ONCE_PROMISE, ReplyTurns::PENDING_TEXT])
        ->and(FollowUpTurns::cards($company))->toHaveCount(1)
        ->and(Turns::handoffs($company))->toBe([]);
});

it('dvě odpovědi na kartě po sobě bez nové zprávy zákazníka: jen jedna podržovací šablona', function () {
    $company = Companies::create('Hájek podlahy');

    $room = waitingOnceCardTurn($company, waitingOncePriceCall(PriceList::confirmedItem($company), 12, 'call_price'));

    expect(waitingOnceTemplates($company, $room))->toBe([ReplyPendingTemplate::NAME])
        ->and(array_column(FollowUpTurns::cards($company), 'status'))->toBe(['pending', 'pending'])
        ->and(Turns::handoffs($company))->toBe([])
        ->and(array_column(Turns::all($company), 'state'))->toBe(['done', 'done']);
});

it('zákazník napíše něco nového a odpověď zase čeká na kartě: šablonu dostane k nové zprávě znovu', function () {
    $company = Companies::create('Hájek podlahy');
    $item = PriceList::confirmedItem($company);
    $room = (string) Rooms::sms($company, WAITING_ONCE_PHONE, 'Kolik stojí vinyl na 12 m²?')->roomId;
    FakeModel::swap([waitingOncePriceCall($item, 12, 'call_first'), ReplyTurns::checkPasses()]);
    Turns::run($company, $room);
    Rooms::sms($company, WAITING_ONCE_PHONE, 'A kolik by to bylo na 20 m²?');
    FakeModel::swap([waitingOncePriceCall($item, 20, 'call_second'), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(waitingOnceTemplates($company, $room))->toBe([ReplyPendingTemplate::NAME, ReplyPendingTemplate::NAME])
        ->and(FollowUpTurns::cards($company))->toHaveCount(2)
        ->and(array_column(Turns::all($company), 'state'))->toBe(['done', 'done']);
});

it('zpráva, kterou parťák zákazníkovi zahajuje sám, reakcí na jeho zprávu není: „ověřím a ozvu se“ odejde', function () {
    Outbound::registerTestModules();
    $company = Companies::create('Hájek podlahy');
    $item = PriceList::confirmedItem($company);
    $room = (string) Rooms::sms($company, WAITING_ONCE_PHONE, 'Kolik stojí vinyl na 12 m²?')->roomId;
    expect(Outbound::send($company, $room, new ReminderTemplate, InitiatedBy::Assistant)->ok())->toBeTrue();
    FakeModel::swap([waitingOncePriceCall($item, 12, 'call_first'), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(waitingOnceTemplates($company, $room))->toBe([ReminderTemplate::NAME, ReplyPendingTemplate::NAME]);
});

it('„mluvím jen já“: druhá odpověď na kartě dostane šablonu předání jen jednou, tah je vyřízený bez předání', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($company);
    Outbound::silent($company, (string) CompanyContext::run($company->id, fn () => RoomCustomer::of($room)));
    FakeModel::swap([ReplyTurns::call('Pošlete mi prosím fotku baterie.'), ReplyTurns::checkPasses()]);
    Turns::run($company, $room);
    Rooms::sms($company, WAITING_ONCE_PHONE, 'A kdy byste mohli přijet?');
    $model = FakeModel::swap([ReplyTurns::call('Kde přesně baterie kape?', [], 'call_second'), ReplyTurns::checkPasses(), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($company, $room);

    expect(waitingOnceTemplates($company, $room))->toBe([HandoffTemplate::NAME])
        ->and(FollowUpTurns::cards($company))->toHaveCount(2)
        ->and(Turns::handoffs($company))->toBe([])
        ->and($model->remaining())->toBe(1)
        ->and(array_column(Turns::all($company), 'state'))->toBe(['done', 'done']);
});

it('předání dvakrát bez odpovědi: zákazník šablonu předání dostane jednou, řemeslník se dozví, že píše znovu', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    FakeModel::swap([waitingOnceHandoff()]);
    Turns::run($company, $room);
    Rooms::sms($company, WAITING_ONCE_PHONE, 'Tak jak to vypadá s tou slevou?');
    FakeModel::swap([waitingOnceHandoff('call_again')]);

    Turns::run($company, $room);

    $notices = CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'notice')->get()->map(fn (object $p) => json_decode($p->payload, true)['text'])->all());

    expect(waitingOnceTemplates($company, $room))->toBe([HandoffTemplate::NAME])
        ->and(Turns::handoffs($company))->toHaveCount(1)
        ->and($notices)->toBe([TurnQuestion::CUSTOMER_BACK])
        ->and(array_column(Turns::all($company), 'state'))->toBe(['done', 'done']);
});

it('tah bez odpovědi po čekajícím předání: řemeslník dostane předání, šablona zálohy znovu neodejde', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    FakeModel::swap([Reply::withText('Nevím.'), ReplyTurns::forcedFails()]);
    Turns::run($company, $room);
    Rooms::sms($company, WAITING_ONCE_PHONE, 'A ještě jedna věc, máte i baterie do sprchy?');
    FakeModel::swap([Reply::withText('Taky nevím.'), ReplyTurns::forcedFails()]);

    Turns::run($company, $room);

    expect(waitingOnceTemplates($company, $room))->toBe([HandoffTemplate::NAME])
        ->and(Turns::handoffs($company))->toHaveCount(2)
        ->and(array_column(Turns::all($company), 'state'))->toBe(['done', 'done']);
});

it('po odpovědi zákazníkovi předání odejde znovu', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    FakeModel::swap([waitingOnceHandoff()]);
    Turns::run($company, $room);
    RecordingOutbound::write($company, $room);
    Rooms::sms($company, WAITING_ONCE_PHONE, 'A ta sleva platí i na baterii?');
    FakeModel::swap([waitingOnceHandoff('call_again')]);

    Turns::run($company, $room);

    expect(array_column(waitingOnceOutbound($company, $room), 'initiated_by'))->toBe(['handoff', 'reply', 'handoff']);
});

it('vrácené nebo nedoručené předání zákazník nemá: další předání odejde', function (string $status) {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    FakeModel::swap([waitingOnceHandoff()]);
    Turns::run($company, $room);
    DB::connection(Connections::OWNER)->table('room_messages')->where('room_id', $room)->where('direction', 'outbound')->update(['status' => $status]);
    Rooms::sms($company, WAITING_ONCE_PHONE, 'Tak jak to vypadá s tou slevou?');
    FakeModel::swap([waitingOnceHandoff('call_again')]);

    Turns::run($company, $room);

    expect(waitingOnceOutbound($company, $room))->toBe([
        ['template' => HandoffTemplate::NAME, 'initiated_by' => 'handoff', 'status' => $status],
        ['template' => HandoffTemplate::NAME, 'initiated_by' => 'handoff', 'status' => 'queued'],
    ]);
})->with(['vrácené' => 'undone', 'nedoručené' => 'failed']);
