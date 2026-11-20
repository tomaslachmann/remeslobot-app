<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Outbound;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * „Mluvím jen já“: odpověď Báry jde řemeslníkovi jako karta (#1071, invariant návrhu §1.3, ADR 0041). Zakladatel
 * 14. 11. 2026 (#216), doslova: „Ano, karta s odpovědí (Recommended)“. Odpověď projde kontrolou jako u karty
 * s cenou (#630), vznikne karta s příkazem `customer_reply` (původ `reply`) a zákazník dostane jednu šablonu
 * předání. Rozhoduje krok brány `silent_customer`. Samotné předání v tomto režimu hlídají `HandoffClaimTest`
 * a `HandoffTemplateTest`. Šev 3: tah s fake modelem nad skutečným režimem zákazník. Tah zapisuje kroky
 * a záznamy volání vlastním spojením, proto čistá databáze.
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

/** Místnost zákazníka v režimu „mluvím jen já“. */
function silentCardRoom(Company $company): string
{
    $room = ReplyTurns::room($company);
    Outbound::silent($company, (string) CompanyContext::run($company->id, fn () => RoomCustomer::of($room)));

    return $room;
}

/** @return list<object> karty schválení firmy */
function silentCards(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'approval')->orderBy('created_at')->get()->all());
}

/** @return array<string, mixed> vstup příkazu karty */
function silentCardInput(object $card): array
{
    return json_decode($card->payload, true)['command']['input'];
}

/** @return list<string> texty odchozích zpráv místnosti */
function silentOutbound(Company $company, string $room): array
{
    return array_column(Turns::outbound($company, $room), 'body');
}

it('odpověď bez tvrzení projde kontrolou a jde na kartu s customer_reply, zákazník dostane jen šablonu předání', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = silentCardRoom($company);
    $model = FakeModel::swap([ReplyTurns::call('Pošlete mi prosím fotku baterie.'), ReplyTurns::checkPasses(), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($company, $room);
    [$card] = silentCards($company);
    $payload = json_decode($card->payload, true);
    [$turn] = Turns::all($company);

    expect(Turns::steps($company))->toContain('gate_decision:propose')
        ->and($model->remaining())->toBe(1)
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(1)
        ->and(silentCards($company))->toHaveCount(1)
        ->and($payload['text'])->toBe('Zákazníkovi bych odpověděla takhle. Můžu to poslat?')
        ->and($payload['command']['type'])->toBe('customer_reply')
        ->and($payload['command']['input']['reply']['text'])->toBe('Pošlete mi prosím fotku baterie.')
        ->and($payload['command']['input']['initiated_by'])->toBe('reply')
        ->and($payload['command']['input']['reply_to_input_id'])->toBe(CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('room_id', $room)->where('direction', 'inbound')->value('id')))
        ->and(silentOutbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('room_id', $room)->where('direction', 'outbound')->get(['template', 'idempotency_key'])->map(fn (object $sent) => (array) $sent)->all()))
        ->toBe([['template' => HandoffTemplate::NAME, 'idempotency_key' => TurnKey::pending(TurnKey::call($turn->id, 1, 0))]])
        ->and(Turns::handoffs($company))->toBe([])
        ->and($turn->state)->toBe('done');
});

it('řemeslník zapne režim v místnosti přes API: odpověď jde na kartu, zákazník dostane jen šablonu předání (#182)', function () {
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    $company = Companies::find($companyId);
    $room = ReplyTurns::room($company);
    $this->withToken($token)->putJson("/api/companies/{$companyId}/rooms/{$room}/reply-mode", ['reply_mode' => 'silent'], IdempotencyKey::header())->assertOk();
    FakeModel::swap([ReplyTurns::call('Pošlete mi prosím fotku baterie.'), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(Turns::steps($company))->toContain('gate_decision:propose')
        ->and(silentCards($company))->toHaveCount(1)
        ->and(silentCardInput(silentCards($company)[0])['reply']['text'])->toBe('Pošlete mi prosím fotku baterie.')
        ->and(silentOutbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT]);
});

it('ani povolená oblast odpověď s cenou nepustí: jde na kartu a zákazník šablonu předání', function () {
    GrantedAreas::install(true);
    $company = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($company);
    $room = silentCardRoom($company);
    FakeModel::swap([ReplyTurns::call('Pokládka vinylu na 12 m² vyjde orientačně {claim:1}.', [['kind' => 'price', 'price_item_id' => $id, 'quantity' => 12]]), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(silentCards($company))->toHaveCount(1)
        ->and(silentCardInput(silentCards($company)[0])['reply']['text'])->toBe('Pokládka vinylu na 12 m² vyjde orientačně 4–5 tisíc.')
        ->and(silentOutbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'notice')->count()))->toBe(0);
});

it('tah skončí textem: vynucené volání a jeho odpověď jde řemeslníkovi jako karta', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = silentCardRoom($company);
    $model = FakeModel::swap([Reply::withText('Pošlete fotku.'), ReplyTurns::forced('Pošlete mi prosím fotku baterie.'), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect($model->remaining())->toBe(0)
        ->and(silentCards($company))->toHaveCount(1)
        ->and(silentCardInput(silentCards($company)[0])['reply']['text'])->toBe('Pošlete mi prosím fotku baterie.')
        ->and(silentOutbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($company))->toBe([])
        ->and(Turns::all($company)[0]->state)->toBe('done');
});

it('po schválení odejde zákazníkovi text z karty i v režimu „mluvím jen já“', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = silentCardRoom($company);
    FakeModel::swap([ReplyTurns::call('Pošlete mi prosím fotku baterie.'), ReplyTurns::checkPasses()]);
    Turns::run($company, $room);
    $card = silentCards($company)[0]->id;

    Proposals::answer($company, Proposals::tradesman($company), $card, ['decision' => 'approve']);
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);

    expect(Proposals::load($company, $card)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(silentOutbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT, 'Pošlete mi prosím fotku baterie.'])
        ->and(CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('room_id', $room)->where('body', 'Pošlete mi prosím fotku baterie.')->value('initiated_by')))->toBe('reply');
});

it('obnova tahu po kartě: druhá karta, druhá šablona ani druhá kontrola nevzniknou', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = silentCardRoom($company);
    $model = FakeModel::swap([ReplyTurns::call('Pošlete mi prosím fotku baterie.'), ReplyTurns::checkPasses()]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    expect(fn () => Turns::run($company, $room))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    Turns::run($company, $room);

    expect(silentCards($company))->toHaveCount(1)
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(1)
        ->and(silentOutbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($company))->toBe([])
        ->and(Turns::all($company)[0]->state)->toBe('done');
});

it('kontrola dvakrát najde slib: karta nevznikne, zákazník jednu šablonu předání a řemeslník předání', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = silentCardRoom($company);
    $model = FakeModel::swap([
        ReplyTurns::call('Zítra u vás budeme.'), ReplyTurns::checkFinds('zítra'),
        ReplyTurns::call('Zítra u vás budeme.', id: 'call_second'), ReplyTurns::checkFinds('zítra'),
        Reply::withText('Tohle se už nezavolá.'),
    ]);

    Turns::run($company, $room);
    $turn = Turns::all($company)[0];

    expect($model->remaining())->toBe(1)
        ->and(silentCards($company))->toBe([])
        ->and(silentOutbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($company))->toEqual([Turns::handoff($turn, 'no_customer_reply', true)]);
});

it('odchozí zprávy šablonu předání odmítnou: karta se stáhne, zákazník nic navíc, řemeslník předání', function () {
    app()->bind(OutboundMessages::class, RecordingOutbound::class);
    RecordingOutbound::reset();
    RecordingOutbound::$rejectWith = 'limit';
    RecordingOutbound::$rejectOnly = HandoffTemplate::NAME;
    $company = Companies::create('Hájek instalatérství');
    $room = silentCardRoom($company);
    $model = FakeModel::swap([ReplyTurns::call('Pošlete mi prosím fotku baterie.'), ReplyTurns::checkPasses(), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($company, $room);
    $turn = Turns::all($company)[0];

    expect($model->remaining())->toBe(1)
        ->and(silentCards($company)[0]->status)->toBe('withdrawn')
        ->and(array_map(fn (array $sent) => RecordingOutbound::template($sent['message']), RecordingOutbound::$sent))->toBe([HandoffTemplate::NAME, HandoffTemplate::NAME])
        ->and(Turns::outbound($company, $room))->toBe([])
        ->and(Turns::handoffs($company))->toEqual([Turns::handoff($turn, 'no_customer_reply', true)])
        ->and($turn->state)->toBe('done');
});

it('režim se zapne mezi bránou a nástrojem: obnovený tah odpověď zastaví bez další placené kontroly', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($company);
    // Brána rozhodla „proveď“ (režim ještě vypnutý) a tah spadl v kontrolním volání; rozhodnutí brány zůstává v kroku.
    $model = FakeModel::swap([ReplyTurns::call('Pošlete mi prosím fotku baterie.'), fn () => throw ModelFailed::because('Výpadek poskytovatele.')]);
    expect(fn () => Turns::run($company, $room))->toThrow(TurnFailed::class);
    Outbound::silent($company, (string) CompanyContext::run($company->id, fn () => RoomCustomer::of($room)));
    $model->push(ReplyTurns::checkPasses());

    Turns::run($company, $room);

    expect(Turns::steps($company))->toContain('gate_decision:execute')
        ->and(Turns::steps($company))->not->toContain('gate_decision:propose')
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(1)
        ->and($model->remaining())->toBe(1)
        ->and(silentCards($company))->toBe([])
        ->and(silentOutbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::all($company)[0]->state)->toBe('done');
});

it('mimo „mluvím jen já“ krok brány odpověď bez tvrzení pustí: odejde hned, bez karty', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($company);
    FakeModel::swap([ReplyTurns::call('Pošlete mi prosím fotku baterie.'), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(Turns::steps($company))->toContain('gate_decision:execute')
        ->and(silentCards($company))->toBe([])
        ->and(silentOutbound($company, $room))->toBe(['Pošlete mi prosím fotku baterie.']);
});
