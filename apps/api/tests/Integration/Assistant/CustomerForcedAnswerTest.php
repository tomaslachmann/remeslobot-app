<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolUse;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Modes\Customer\CustomerMode;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Assistant\TurnFinish;
use App\Domain\Company\Company;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Zákaznický tah bez odpovědi dostane vynucené volání (#1070, invariant návrhu §1.3): Bára skončí textem bez
 * `reply_customer`, režim zákazník chce jedno volání se schématem `reply_customer` a záloha (šablona předání
 * a otázka řemeslníkovi) přijde až po něm. Po předání a tam, kam text modelu nesmí, se nevynucuje; kartu
 * schválení hlídá `GrantedAppointmentsTurnTest`, navazující tah `CustomerFollowUpTest`. Šev 3: tah s fake modelem nad skutečným režimem zákazník.
 * Tah zapisuje kroky a záznamy volání vlastním spojením, proto čistá databáze.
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

/** Volání modelu v tahu (bez kontrolních volání odpovědi). */
function forcedTurnCalls(FakeModel $model): array
{
    return array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN));
}

/** @return list<string> texty odchozích zpráv místnosti */
function forcedOutbound(Company $company, string $room): array
{
    return array_column(Turns::outbound($company, $room), 'body');
}

it('text bez reply_customer dostane jedno vynucené volání se schématem reply_customer a zákazník dostane jen odpověď po kontrole', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($company);
    $model = FakeModel::swap([Reply::withText('Pošlete fotku baterie.'), ReplyTurns::forced('Pošlete mi prosím fotku baterie.'), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);
    [$turn] = Turns::all($company);
    [$first, $forced] = forcedTurnCalls($model);

    expect($model->remaining())->toBe(0)
        ->and(forcedTurnCalls($model))->toHaveCount(2)
        ->and([$first->toolUse, $forced->toolUse])->toBe([ToolUse::Auto, ToolUse::None])
        ->and($forced->outputSchema?->name)->toBe(ReplyCustomerTool::NAME)
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(1)
        // Text mimo nástroj zákazník nedostane, jen vynucenou odpověď pod klíčem jejího kroku.
        ->and(forcedOutbound($company, $room))->toBe(['Pošlete mi prosím fotku baterie.'])
        ->and(CompanyContext::run($company->id, fn () => app(CustomerOutbox::class)->hasMessage([TurnKey::call($turn->id, 2, 0)])))->toBeTrue()
        ->and(Turns::handoffs($company))->toBe([])
        ->and($turn->state)->toBe('done');
});

it('vynucená odpověď po čtecím nástroji nese jeho volání i výsledek a odejde zákazníkovi', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($company);
    $model = FakeModel::swap([Reply::withToolCall('lookup', [], id: 'call_lookup'), Reply::withText('Zítra můžu.'), ReplyTurns::forced('Ozvu se vám zítra.'), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);
    [$afterLookup, $forced] = array_slice(forcedTurnCalls($model), 1);

    expect($forced->messages)->toEqual($afterLookup->messages)
        ->and($forced->outputSchema?->name)->toBe(ReplyCustomerTool::NAME)
        ->and(forcedOutbound($company, $room))->toBe(['Ozvu se vám zítra.'])
        ->and(Turns::handoffs($company))->toBe([]);
});

it('vynucená odpověď, která neprojde kontrolou, další pokus nedostane: zákazník jednu šablonu předání a řemeslník předání', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($company);
    $model = FakeModel::swap([Reply::withText('Bude to stát 500 Kč.'), ReplyTurns::forced('Bude to stát 500 Kč.'), ReplyTurns::checkFinds('500 Kč')]);

    Turns::run($company, $room);
    [$turn] = Turns::all($company);

    expect($model->remaining())->toBe(0)
        ->and(forcedTurnCalls($model))->toHaveCount(2)
        ->and(forcedOutbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($company))->toEqual([Turns::handoff($turn, 'no_customer_reply', customerNotified: true)])
        ->and($turn->state)->toBe('done');
});

it('vynucená odpověď mimo schéma se neopakuje: tah skončí zálohou, zákazník jednu šablonu předání', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($company);
    $model = FakeModel::swap([Reply::withText('Nevím.'), ReplyTurns::forcedFails()]);

    Turns::run($company, $room);
    [$turn] = Turns::all($company);

    expect($model->prompts())->toHaveCount(2)
        ->and(Turns::steps($company))->toBe(['model_reply', 'model_failure', 'proposal'])
        ->and(forcedOutbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($company))->toEqual([Turns::handoff($turn, 'no_customer_reply', customerNotified: true)]);
});

it('vynucená odpověď s tvrzením handoff předá věc řemeslníkovi: zákazník jen šablonu z volání a tah skončí bez zálohy', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($company);
    $model = FakeModel::swap([Reply::withText('Na slevu se zeptám.'), ReplyTurns::forced('Zeptám se.', [forcedHandoffClaim()])]);

    Turns::run($company, $room);
    [$turn] = Turns::all($company);

    // Předání nese téma z tvrzení: vzniklo z vynucené odpovědi, ne ze zálohy (ta téma nemá a poslala by druhou šablonu).
    $handoff = Turns::handoff($turn, 'no_customer_reply', customerNotified: true);
    $handoff['payload'] = [...$handoff['payload'], 'topic_kind' => 'discount', 'requested_discount_bp' => 2000, 'quote_id' => null];

    expect($model->remaining())->toBe(0)
        ->and(forcedTurnCalls($model))->toHaveCount(2)
        ->and(forcedOutbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($company))->toEqual([$handoff])
        ->and($turn->state)->toBe('done');
});

it('odkaz waiting_for na čekající otázku vynucení nebrání: zákazník dostane jen vynucenou odpověď a nové předání nevznikne', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($company);
    $waiting = Proposals::question($company, $room);
    $model = FakeModel::swap([
        Reply::withToolCall(AskTradesmanTool::NAME, ['waiting_for' => $waiting]),
        Reply::withText('Čekám.'),
        ReplyTurns::forced('Připomněla jsem to, ozveme se vám.'),
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($company, $room);
    [$turn] = Turns::all($company);

    expect($model->remaining())->toBe(0)
        ->and(forcedTurnCalls($model))->toHaveCount(3)
        ->and(forcedOutbound($company, $room))->toBe(['Připomněla jsem to, ozveme se vám.'])
        ->and(Turns::handoffs($company))->toBe([])
        ->and($turn->state)->toBe('done');
});

it('v režimu „mluvím jen já“ se vynucuje: odpověď jde řemeslníkovi na kartu, zákazník dostane jen šablonu předání (#1071)', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($company);
    Outbound::silent($company, (string) CompanyContext::run($company->id, fn () => RoomCustomer::of($room)));
    $model = FakeModel::swap([Reply::withText('Pošlete fotku.'), ReplyTurns::forced('Pošlete mi prosím fotku baterie.'), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect($model->remaining())->toBe(0)
        ->and(forcedTurnCalls($model))->toHaveCount(2)
        ->and(forcedOutbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'approval')->count()))->toBe(1)
        ->and(Turns::handoffs($company))->toBe([]);
});

it('po předání s odmítnutou šablonou režim volání nevynutí, ani když tah končí textem', function (int $turns) {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    RecordingOutbound::reset();
    $before = 0;
    foreach (range(1, $turns) as $run) {
        if ($run > 1) {
            Rooms::sms($company, '+420777123456', 'Tak jak to vypadá s tou slevou?');
        }
        // Předchozí tah šablonu poslal a jeho otázka čeká; odmítne se až šablona tahu, o který jde: ten zákazníkovi nic nepředá.
        RecordingOutbound::$rejectWith = $run === $turns ? 'limit' : null;
        RecordingOutbound::$rejectOnly = HandoffTemplate::NAME;
        $model = FakeModel::swap([ReplyTurns::call('Zeptám se.', [forcedHandoffClaim()])]);
        $before = count(Turns::outbound($company, $room));
        Turns::run($company, $room);
        if ($run === 1) {
            // Pod záznamníkem s klíčem zprávy (#1070, L3) první tah předá zákazníkovi nejvýš jednu šablonu, ne ještě šablonu zálohy.
            expect(Turns::outbound($company, $room))->toHaveCount($turns === 1 ? 0 : 1);
        }
    }
    $rows = Turns::all($company);
    $turn = CompanyContext::run($company->id, fn () => TurnRecord::query()->whereKey(end($rows)->id)->firstOrFail()->turn());
    $inputs = new TurnInputs([new TurnInput($turn->lastInputId, 'sms', 'Dáte mi slevu?', CarbonImmutable::now())], null);
    // Napřímo, ne přes šev: tah výše skončil voláním a to jádro nevynucuje samo (TurnAnswer::ask), takže by prošel
    // i bez výjimek. Výjimky pro předání a odkaz `reply_customer` rozhodují jen u textového konce (druhá linie).

    $finish = app(CustomerMode::class)->finish(new TurnEnd($turn, $inputs, Reply::withText('Zeptám se.'), 0));

    expect($finish)->toEqual(TurnFinish::fallBack(FallbackReason::NoCustomerReply))
        ->and($model->remaining())->toBe(0)
        ->and(Turns::outbound($company, $room))->toHaveCount($before)
        ->and(Turns::handoffs($company))->toHaveCount(1);
})->with([
    'otázka předání z tahu' => [1],
    'odkaz na předání, které už čeká (pending_question)' => [2],
]);

function forcedHandoffClaim(): array
{
    return ['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => 2000, 'quote_id' => null];
}
