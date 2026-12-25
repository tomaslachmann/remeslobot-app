<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\Customer\CustomerDelivery;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Replies\ReplyPendingTemplate;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Tools\Outcome\ToolHandover;
use App\Domain\Assistant\Tools\Outcome\ToolTemplate;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Company\Company;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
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

/*
 * Šablony, které tah posílá místo odpovědi, mají vlastní původ (#529): šablona předání `handoff`
 * (zakladatel 5. 11. 2026: „Nepočítá se (Recommended)“) a „ověřím to a ozvu se“ `reply_pending` (17. 11. 2026:
 * „Taky nepočítat (Recommended)“). Odejdou jako odpověď, ale zprávu zákazníka nekryjí. Šev 3: tah s fake
 * modelem nad skutečným režimem zákazník; každá cesta, kudy režim šablonu posílá, jde s původem z modulu
 * šablony, odpověď Báry dál s původem `reply`. Co z původu plyne pro shrnutí po přiřazení, hlídá `RoomAssignmentApiTest`, pro
 * kontroly odesílání a strop `HandoffOriginLimitsTest`.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    PriceList::acceptSignatures();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
});

afterEach(fn () => Turns::repairInserts());

/** @return list<array{template: string|null, initiated_by: string}> odchozí zprávy místnosti: šablona a původ */
function handoffOrigins(Company $company, string $room): array
{
    return CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('room_id', $room)->where('direction', 'outbound')
        ->orderBy('created_at')->orderBy('id')->get(['template', 'initiated_by'])->map(fn (object $sent) => (array) $sent)->all());
}

it('samotné předání (#1069): šablona z volání jde s původem handoff', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    FakeModel::swap([ReplyTurns::call('Slevu vám dá.', [['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => 2000, 'quote_id' => null]])]);

    Turns::run($company, $room);

    expect(handoffOrigins($company, $room))->toBe([['template' => HandoffTemplate::NAME, 'initiated_by' => 'handoff']]);
});

it('záloha tahu bez odpovědi: šablona předání pod klíčem zálohy jde s původem handoff', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    FakeModel::swap([Reply::withText('Nevím.'), ReplyTurns::forcedFails()]);

    Turns::run($company, $room);

    expect(handoffOrigins($company, $room))->toBe([['template' => HandoffTemplate::NAME, 'initiated_by' => 'handoff']]);
});

it('„mluvím jen já“ s kartou: šablona předání jde s původem handoff, odpověď na kartě zůstává reply', function () {
    GrantedAreas::install(false);
    $company = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($company);
    Outbound::silent($company, (string) CompanyContext::run($company->id, fn () => RoomCustomer::of($room)));
    FakeModel::swap([ReplyTurns::call('Pošlete mi prosím fotku baterie.'), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);
    $card = CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'approval')->sole());

    expect(handoffOrigins($company, $room))->toBe([['template' => HandoffTemplate::NAME, 'initiated_by' => 'handoff']])
        ->and(json_decode($card->payload, true)['command']['input']['initiated_by'])->toBe('reply');
});

it('karta s cenou mimo „mluvím jen já“: šablona „ověřím a ozvu se“ jde s původem reply_pending', function () {
    GrantedAreas::install(false);
    $company = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($company);
    $room = (string) Rooms::sms($company, '+420777123456', 'Kolik stojí vinyl na 12 m²?')->roomId;
    FakeModel::swap([ReplyTurns::call('Pokládka vinylu na 12 m² vyjde {claim:1}.', [['kind' => 'price', 'price_item_id' => $id, 'quantity' => 12]]), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(handoffOrigins($company, $room))->toBe([['template' => ReplyPendingTemplate::NAME, 'initiated_by' => 'reply_pending']]);
});

it('šablonu bez původu odpovědi tahu tah neodešle: chyba programu a zpráva pod klíčem šablony nevznikne', function () {
    Outbound::registerTestModules();
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    $input = (string) CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('room_id', $room)->where('direction', 'inbound')->value('id'));
    $turn = new AssistantTurn((string) Str::uuid7(), $company->id, AssistantMode::Customer, RoomTurnSubject::NAME, $room, null, $input, 'test-1', CarbonImmutable::now());
    $callKey = TurnKey::call($turn->id, 1, 0);

    expect(fn () => app(CustomerDelivery::class)->handOver(Actor::assistant($company->id), $turn, $callKey, new ToolOutcome('Připomínka.', handover: new ToolHandover(template: new ToolTemplate(ReminderTemplate::NAME)))))
        ->toThrow(LogicException::class, 'nemá původ odpovědi tahu')
        ->and(CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('idempotency_key', TurnKey::template($callKey))->exists()))->toBeFalse();
});

it('odpověď Báry po kontrole jde dál s původem reply', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($company);
    FakeModel::swap([ReplyTurns::call('Dobrý den, o jakou baterii jde?'), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(handoffOrigins($company, $room))->toBe([['template' => null, 'initiated_by' => 'reply']]);
});
