<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\FollowUp\LeftWaiting\PrincipalWillReplyTemplate;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Replies\ReplyPendingTemplate;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\IncomingMessage;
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
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\People;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;
use Tests\Support\Rooms\WriteOutbound;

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
    // Konzumenti událostí začínají „od teď“ (`StartFrom::Now`): kurzor musí stát před kartami testu.
    app(EventConsumers::class)->run();
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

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
function waitingOncePriceCall(string $item, int $quantity, string $callId, ?bool $stands = null): Reply
{
    return ReplyTurns::call("Pokládka vinylu na {$quantity} m² vyjde {claim:1}.", [['kind' => 'price', 'price_item_id' => $item, 'quantity' => $quantity]], $callId, stands: $stands);
}

/** Předání slevy tvrzením `handoff`: zákazník šablonu předání, řemeslník otázku. */
function waitingOnceHandoff(string $callId = 'call_reply'): Reply
{
    return ReplyTurns::call('Zeptám se.', [['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => 2000, 'quote_id' => null]], $callId);
}

/**
 * Tah z karty (#810): zákazník se zeptal, Bára se zeptala řemeslníka a v tomtéž tahu zákazníkovi odpověděla
 * odpovědí `$answer` (před kontrolou), řemeslník pak ťukl na možnost se slevou. `$meanwhile` proběhne před ťuknutím.
 * Navazující tah dá slevu na kartu; zákazník mezitím nic nenapsal. Vrátí místnost.
 */
function waitingOnceCardTurn(Company $company, Reply $answer, ?Closure $meanwhile = null): string
{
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
    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Řemeslník vám dá slevu 10 %.', [['kind' => 'relayed_discount']], stands: false), ReplyTurns::checkPasses()]);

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

it('dvě odpovědi na kartě po sobě bez nové zprávy zákazníka: jen jedna podržovací šablona, novější karta nahradí starou (#1990)', function () {
    $company = Companies::create('Hájek podlahy');

    $room = waitingOnceCardTurn($company, waitingOncePriceCall(PriceList::confirmedItem($company), 12, 'call_price'));

    expect(waitingOnceTemplates($company, $room))->toBe([ReplyPendingTemplate::NAME])
        // Dvě karty z téže vteřiny: pořadí podle `created_at` dané není, rozhoduje stav a řetěz.
        ->and(array_column(FollowUpTurns::cards($company), 'status'))->toEqualCanonicalizing(['withdrawn', 'pending'])
        ->and(collect(FollowUpTurns::cards($company))->sole(fn (object $card): bool => $card->status === 'pending')->supersedes_id)->not->toBeNull()
        ->and(Turns::handoffs($company))->toBe([])
        ->and(array_column(Turns::all($company), 'state'))->toBe(['done', 'done']);
});

it('zákazník napíše něco nového a odpověď zase čeká na kartě: nástupce karty šablonu znovu nepošle, slib z řetězu platí (#1990 N1)', function () {
    $company = Companies::create('Hájek podlahy');
    $item = PriceList::confirmedItem($company);
    $room = (string) Rooms::sms($company, WAITING_ONCE_PHONE, 'Kolik stojí vinyl na 12 m²?')->roomId;
    FakeModel::swap([waitingOncePriceCall($item, 12, 'call_first'), ReplyTurns::checkPasses()]);
    Turns::run($company, $room);
    Rooms::sms($company, WAITING_ONCE_PHONE, 'A kolik by to bylo na 20 m²?');
    FakeModel::swap([waitingOncePriceCall($item, 20, 'call_second', false), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(waitingOnceTemplates($company, $room))->toBe([ReplyPendingTemplate::NAME])
        ->and(array_column(FollowUpTurns::cards($company), 'status'))->toEqualCanonicalizing(['withdrawn', 'pending'])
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
    $model = FakeModel::swap([ReplyTurns::call('Kde přesně baterie kape?', [], 'call_second', stands: false), ReplyTurns::checkPasses(), Reply::withText('Tohle se už nezavolá.')]);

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

it('po odpovědi zákazníkovi předání odejde znovu, k nové zprávě; bez další odpovědi už ne', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    FakeModel::swap([waitingOnceHandoff()]);
    Turns::run($company, $room);
    RecordingOutbound::write($company, $room);
    $again = Rooms::sms($company, WAITING_ONCE_PHONE, 'A ta sleva platí i na baterii?');
    FakeModel::swap([waitingOnceHandoff('call_again')]);
    Turns::run($company, $room);
    Rooms::sms($company, WAITING_ONCE_PHONE, 'Tak co?');
    FakeModel::swap([waitingOnceHandoff('call_third')]);

    Turns::run($company, $room);

    $second = CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('room_id', $room)->where('template', HandoffTemplate::NAME)
        ->orderByDesc('created_at')->orderByDesc('id')->value('reply_to_id'));
    expect(array_column(waitingOnceOutbound($company, $room), 'initiated_by'))->toBe(['handoff', 'reply', 'handoff'])
        ->and($second)->toBe($again->messageId);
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

it('řemeslník věc vyřídil mimo zprávy a karta předání už nečeká: na novou věc zákazník šablonu předání dostane znovu', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    FakeModel::swap([waitingOnceHandoff()]);
    Turns::run($company, $room);
    DB::connection(Connections::OWNER)->table('proposals')->where('type', 'question')->update(['status' => 'withdrawn']);
    Rooms::sms($company, WAITING_ONCE_PHONE, 'A dáte slevu i na baterii?');
    FakeModel::swap([waitingOnceHandoff('call_again')]);

    Turns::run($company, $room);

    expect(waitingOnceTemplates($company, $room))->toBe([HandoffTemplate::NAME, HandoffTemplate::NAME])
        ->and(Turns::handoffs($company))->toHaveCount(2);
});

it('po stažené kartě předání čeká jen oznámení „Znovu píše zákazník.“: na odpověď nečeká, šablona předání odejde znovu', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    FakeModel::swap([waitingOnceHandoff()]);
    Turns::run($company, $room);
    Rooms::sms($company, WAITING_ONCE_PHONE, 'Tak jak to vypadá s tou slevou?');
    FakeModel::swap([waitingOnceHandoff('call_again')]);
    Turns::run($company, $room);
    DB::connection(Connections::OWNER)->table('proposals')->where('type', 'question')->update(['status' => 'withdrawn']);
    Rooms::sms($company, WAITING_ONCE_PHONE, 'A dáte slevu i na baterii?');
    FakeModel::swap([waitingOnceHandoff('call_third')]);

    Turns::run($company, $room);

    // Oznámení z druhého tahu pořád čeká, ale odpověď na něj řemeslník nedluží (není `CustomerLeftWaitingType`).
    $open = CompanyContext::run($company->id, fn () => DB::table('proposals')->where('status', 'pending')->orderBy('created_at')->pluck('type')->all());
    expect($open)->toBe(['notice', 'question'])
        ->and(waitingOnceTemplates($company, $room))->toBe([HandoffTemplate::NAME, HandoffTemplate::NAME]);
});

it('mezi předáními jen „ověřím a ozvu se“: ta odpovědí není, druhá šablona předání neodejde', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    FakeModel::swap([waitingOnceHandoff()]);
    Turns::run($company, $room);
    Rooms::sms($company, WAITING_ONCE_PHONE, 'A kolik by stál vinyl na 12 m²?');
    FakeModel::swap([waitingOncePriceCall(PriceList::confirmedItem($company), 12, 'call_price'), ReplyTurns::checkPasses()]);
    Turns::run($company, $room);
    Rooms::sms($company, WAITING_ONCE_PHONE, 'Tak jak to vypadá s tou slevou?');
    FakeModel::swap([waitingOnceHandoff('call_again')]);

    Turns::run($company, $room);

    expect(waitingOnceTemplates($company, $room))->toBe([HandoffTemplate::NAME, ReplyPendingTemplate::NAME]);
});

it('tah karty poslal „ověřím a ozvu se“ a předání z dřívějška čeká: po zamítnutí karty „ozve se vám sám“ odejde', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    FakeModel::swap([waitingOnceHandoff()]);
    Turns::run($company, $room);
    Rooms::sms($company, WAITING_ONCE_PHONE, 'A kolik by stál vinyl na 12 m²?');
    FakeModel::swap([waitingOncePriceCall(PriceList::confirmedItem($company), 12, 'call_price'), ReplyTurns::checkPasses()]);
    Turns::run($company, $room);

    // Tah karty zákazníkovi slíbil odpověď; předání z prvního tahu pořád čeká, to ale slib neruší.
    Proposals::answer($company, Proposals::tradesman($company), FollowUpTurns::cards($company)[0]->id, ['decision' => 'decline']);
    Turns::drainEvents();

    expect(waitingOnceTemplates($company, $room))->toBe([HandoffTemplate::NAME, ReplyPendingTemplate::NAME, PrincipalWillReplyTemplate::NAME]);
});

it('karta bez tahu pořád čeká: druhá šablona předání neodejde', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    FakeModel::swap([waitingOnceHandoff()]);
    Turns::run($company, $room);
    DB::connection(Connections::OWNER)->table('proposals')->where('type', 'question')->update(['status' => 'withdrawn']);
    // Kartu bez tahu zakládá kód mimo tah (třeba otázka na víkend), řemeslník na ni pořád neodpověděl.
    $card = new RaiseProposal(QuestionType::NAME, RoomSubject::NAME, $room, ['kind' => 'text', 'text' => 'Poslat to i o víkendu?', 'options' => ['Ano', 'Ne']], 'test:no-turn');
    expect(Proposals::send($company, $card)->ok())->toBeTrue();
    Rooms::sms($company, WAITING_ONCE_PHONE, 'Tak jak to vypadá s tou slevou?');
    FakeModel::swap([waitingOnceHandoff('call_again')]);

    Turns::run($company, $room);

    expect(waitingOnceTemplates($company, $room))->toBe([HandoffTemplate::NAME]);
});

it('„mluvím jen já“: zamítnutá druhá karta (nástupce první) „ozve se vám sám“ nepošle a řemeslníkovi nehlásí, že zprávu poslat nešlo', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($company);
    Outbound::silent($company, (string) CompanyContext::run($company->id, fn () => RoomCustomer::of($room)));
    FakeModel::swap([ReplyTurns::call('Pošlete mi prosím fotku baterie.'), ReplyTurns::checkPasses()]);
    Turns::run($company, $room);
    Rooms::sms($company, WAITING_ONCE_PHONE, 'A kdy byste mohli přijet?');
    FakeModel::swap([ReplyTurns::call('Kde přesně baterie kape?', [], 'call_second', stands: false), ReplyTurns::checkPasses()]);
    Turns::run($company, $room);

    // Čekající je jen nástupce (#1990); `created_at` je po vteřinách, pořadí dvou karet z jedné vteřiny dané není.
    $successor = collect(FollowUpTurns::cards($company))->sole(fn (object $card): bool => $card->status === 'pending');
    expect($successor->supersedes_id)->not->toBeNull();

    Proposals::answer($company, Proposals::tradesman($company), $successor->id, ['decision' => 'decline']);
    Turns::drainEvents();

    expect(waitingOnceTemplates($company, $room))->toBe([HandoffTemplate::NAME])
        ->and(CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'notice')->count()))->toBe(0);
});

it('„mluvím jen já“ zastaví odpověď ve frontě, předání už čeká: karta vznikne, druhá šablona předání neodejde', function () {
    Outbound::at('2026-11-03 10:00');
    $company = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($company);
    FakeModel::swap([waitingOnceHandoff()]);
    Turns::run($company, $room);
    Rooms::sms($company, WAITING_ONCE_PHONE, 'A kdy byste mohli přijet?');
    FakeModel::swap([ReplyTurns::call('Pošlete mi prosím fotku baterie.', [], 'call_second'), ReplyTurns::checkPasses()]);
    Turns::run($company, $room);

    Outbound::silent($company, (string) CompanyContext::run($company->id, fn () => RoomCustomer::of($room)));
    Outbound::dispatch('2026-11-03 10:02');
    Turns::drainEvents();

    $outbound = waitingOnceOutbound($company, $room);
    expect(array_column($outbound, 'template'))->toBe([HandoffTemplate::NAME, null])
        ->and($outbound[1]['status'])->toBe('withdrawn')
        ->and(CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'approval')->count()))->toBe(1);
});

it('šablona i karta předání čekají v místnosti sloučené s místností zákazníka: druhá šablona předání neodejde', function () {
    $company = Companies::create('Hájek podlahy');
    $person = People::create($company, 'Jana', WAITING_ONCE_PHONE);
    $hidden = (string) Rooms::receive($company, new IncomingMessage('sms', 'test', 'hidden', 'Dáte mi slevu?', conversationKey: 'hidden'))->roomId;
    Proposals::question($company, $hidden);
    $room = (string) CompanyActions::run($company, new AssignRoom($hidden, $person))->data['room_id'];
    // Šablonu předání zákazník má a karta k ní čeká, obojí ve zdrojové místnosti: přiřazení zprávy přesune, takže
    // šablona tam zůstane jen zapsaná po něm. Sloučení tedy musí brát odchozí zprávy i karty.
    app(Actions::class)->run(Actor::assistant($company->id), new WriteOutbound($hidden, 'sms', ReplyTurns::HANDOFF_TEXT, InitiatedBy::Handoff->value, template: HandoffTemplate::NAME), 'test:outbound:hidden');
    Rooms::sms($company, WAITING_ONCE_PHONE, 'Tak co ta sleva?');
    FakeModel::swap([waitingOnceHandoff('call_again')]);

    Turns::run($company, $room);

    expect(waitingOnceTemplates($company, $room))->toBe([])
        ->and(Turns::handoffs($company))->toHaveCount(1);
});

it('místnosti se sloučily, šablona předání ještě neodešla: odejde právě jednou', function () {
    $company = Companies::create('Hájek podlahy');
    $person = People::create($company, 'Jana', WAITING_ONCE_PHONE);
    $hidden = (string) Rooms::receive($company, new IncomingMessage('sms', 'test', 'hidden', 'Dáte mi slevu?', conversationKey: 'hidden'))->roomId;
    Proposals::question($company, $hidden);
    $room = (string) CompanyActions::run($company, new AssignRoom($hidden, $person))->data['room_id'];

    foreach (['Tak co ta sleva?', 'Haló, platí ta sleva?'] as $at => $text) {
        Rooms::sms($company, WAITING_ONCE_PHONE, $text);
        FakeModel::swap([waitingOnceHandoff("call_{$at}")]);
        Turns::run($company, $room);
    }

    expect(waitingOnceTemplates($company, $room))->toBe([HandoffTemplate::NAME]);
});

it('šablona předání odešla před sloučením a přesunula se s místností: druhá neodejde', function () {
    $company = Companies::create('Hájek podlahy');
    $person = People::create($company, 'Jana', WAITING_ONCE_PHONE);
    $hidden = (string) Rooms::receive($company, new IncomingMessage('sms', 'test', 'hidden', 'Dáte mi slevu?', conversationKey: 'hidden'))->roomId;
    Proposals::question($company, $hidden);
    app(Actions::class)->run(Actor::assistant($company->id), new WriteOutbound($hidden, 'sms', ReplyTurns::HANDOFF_TEXT, InitiatedBy::Handoff->value, template: HandoffTemplate::NAME), 'test:outbound:hidden');
    $room = (string) CompanyActions::run($company, new AssignRoom($hidden, $person))->data['room_id'];
    Rooms::sms($company, WAITING_ONCE_PHONE, 'Tak co ta sleva?');
    FakeModel::swap([waitingOnceHandoff('call_again')]);

    Turns::run($company, $room);

    expect(waitingOnceTemplates($company, $room))->toBe([HandoffTemplate::NAME]);
});
