<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\CheckFacts;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\CorrectsMessage\CorrectsMessageClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Price\PriceClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardAnswers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Tvrzení `corrects_message` přes šev tahu s fake modelem (#633, návrh §2.2 `corrects_message_id`):
 * oporu dá jen zpráva Báry v místnosti zákazníka tahu, která odešla nebo možná odešla (zakladatel
 * 14. 11. 2026: „Jen odeslané zprávy Báry (Recommended)“), a oprava jde vždy ke schválení (#84), i když
 * by stejná odpověď bez opravy odešla sama. Opravu bez tvrzení najde kontrolní volání (model, #84), proto ji
 * tu fake kontrola pustí jako obyčejnou odpověď. Id opravované zprávy má model v historii místnosti a původní
 * zpráva po opravě zůstává beze změny (#84). Kartu podrobně hlídá `ReplyCardTest` (#630).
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

/** Text, kterým Bára v testu opravuje dřívější zprávu. */
const CORRECTION_TEXT = 'Omlouvám se, v minulé zprávě jsem se spletla, ozve se vám řemeslník.';

/**
 * Místnost, kde Bára zákazníkovi už jednou odpověděla a zákazník napsal znovu; vrátí místnost,
 * její odchozí a příchozí zprávu. První zprávu zodpověděl dřívější tah, takže odpověď Báry (se stavem nebo autorem
 * `$changes`) je v historii místnosti dalšího tahu i s id, jak ji model při opravě vidí (`RoomTurnSubject::describe`).
 *
 * @param  array<string, string|bool>  $changes
 * @return array{room: string, outbound: string, inbound: string}
 */
function correctionRoom(Company $company, string $phone = '+420777123456', array $changes = []): array
{
    $first = Rooms::sms($company, $phone, 'Kdy byste mohli přijet?');
    $room = (string) $first->roomId;
    Turns::finished($company, AssistantMode::Customer, $room, lastInputId: (string) $first->messageId);
    $outbound = $changes === [] ? RecordingOutbound::write($company, $room) : correctionMessage($company, $room, $changes);
    $inbound = (string) Rooms::sms($company, $phone, 'Takže to platí?')->messageId;

    return ['room' => $room, 'outbound' => $outbound, 'inbound' => $inbound];
}

/**
 * Další odchozí zpráva místnosti `$room` s jiným stavem nebo autorem, než má zpráva parťáka z testu.
 *
 * @param  array<string, string|bool>  $changes
 */
function correctionMessage(Company $company, string $room, array $changes): string
{
    $id = RecordingOutbound::write($company, $room);
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $id)->update($changes);

    return $id;
}

/** @return array{kind: string, message_id: string} */
function correctsClaim(string $messageId): array
{
    return ['kind' => CorrectsMessageClaim::NAME, 'message_id' => $messageId];
}

/** @return list<object> karty schválení firmy */
function correctionCards(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'approval')->orderBy('created_at')->get()->all());
}

/** @return list<object> všechny návrhy firmy, karty i zprávy řemeslníkovi */
function correctionProposals(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->get()->all());
}

it('oprava odchozí zprávy místnosti jde na kartu, i když by stejná odpověď bez opravy odešla sama', function (bool $corrects) {
    $company = Companies::create('Hájek instalatérství');
    ['room' => $room, 'outbound' => $outbound] = correctionRoom($company);
    $model = FakeModel::swap([ReplyTurns::call(CORRECTION_TEXT, $corrects ? [correctsClaim($outbound)] : []), ReplyTurns::checkPasses(), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($company, $room);
    $cards = correctionCards($company);

    expect(ReplyTurns::checkCalls($model))->toHaveCount(1)
        ->and(collect(Turns::all($company))->last()->state)->toBe('done')
        ->and(Turns::handoffs($company))->toBe([]);

    if (! $corrects) {
        expect(Turns::steps($company))->not->toContain('gate_decision:propose')
            ->and($cards)->toBe([])
            ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe(['Ozvu se.', CORRECTION_TEXT]);

        return;
    }
    $reply = json_decode($cards[0]->payload, true)['command']['input']['reply'];

    expect(Turns::steps($company))->toContain('gate_decision:propose')
        ->and(GrantedAreas::$asked)->not->toContain(CorrectsMessageClaim::class)
        ->and(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0])[0])->toBe(['kind' => CorrectsMessageClaim::NAME, 'message_id' => $outbound])
        ->and($cards)->toHaveCount(1)
        ->and($reply['text'])->toBe(CORRECTION_TEXT)
        ->and($reply['claims'])->toBe([correctsClaim($outbound)])
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe(['Ozvu se.', ReplyTurns::PENDING_TEXT]);
})->with(['s opravou' => true, 'bez opravy odejde sama' => false]);

it('povolení oblasti pro cenu opravu bez karty nepustí: rozhoduje nejpřísnější tvrzení', function () {
    $company = Companies::create('Hájek podlahy');
    $item = PriceList::confirmedItem($company);
    ['room' => $room, 'outbound' => $outbound] = correctionRoom($company);
    GrantedAreas::install(true, onlyFor: CompanyContext::run($company->id, fn () => RoomCustomer::of($room)), onlyType: PriceClaim::class);
    FakeModel::swap([
        ReplyTurns::call('Omlouvám se, spletla jsem se, pokládka vyjde {claim:1}.', [['kind' => 'price', 'price_item_id' => $item, 'quantity' => 12], correctsClaim($outbound)]),
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($company, $room);

    expect(Turns::steps($company))->toContain('gate_decision:propose')
        ->and(Turns::steps($company))->not->toContain('gate_decision:execute_and_notify')
        ->and(GrantedAreas::$asked)->toContain(PriceClaim::class)
        ->and(GrantedAreas::$asked)->not->toContain(CorrectsMessageClaim::class)
        ->and(correctionCards($company))->toHaveCount(1)
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe(['Ozvu se.', ReplyTurns::PENDING_TEXT]);
});

it('povolení všech oblastí (i oblasti zpráv) opravu bez karty nepustí: zákazník dostane jen čekací šablonu (#1612)', function () {
    $company = Companies::create('Hájek instalatérství');
    ['room' => $room, 'outbound' => $outbound] = correctionRoom($company);
    GrantedAreas::install(true);
    FakeModel::swap([ReplyTurns::call(CORRECTION_TEXT, [correctsClaim($outbound)]), ReplyTurns::checkPasses(), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($company, $room);

    expect(Turns::steps($company))->toContain('gate_decision:propose')
        ->and(Turns::steps($company))->not->toContain('gate_decision:execute_and_notify')
        ->and(correctionCards($company))->toHaveCount(1)
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe(['Ozvu se.', ReplyTurns::PENDING_TEXT]);
});

it('zpráva Báry, která odešla nebo možná odešla, oporu dá a oprava jde na kartu', function (array $changes) {
    $company = Companies::create('Hájek instalatérství');
    ['room' => $room, 'outbound' => $message] = correctionRoom($company, changes: $changes);
    FakeModel::swap([ReplyTurns::call(CORRECTION_TEXT, [correctsClaim($message)]), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(Turns::steps($company))->toContain('gate_decision:propose')
        ->and(correctionCards($company))->toHaveCount(1)
        ->and(json_decode(correctionCards($company)[0]->payload, true)['command']['input']['reply']['claims'])->toBe([correctsClaim($message)]);
})->with([
    'předává se' => [['status' => 'dispatching']],
    'neví se, jestli došla' => [['status' => 'unknown']],
    'nový pokus zprávy, o které se neví, jestli došla (#752)' => [['status' => 'queued', 'retries_unknown' => true]],
    'doručená' => [['status' => 'delivered']],
    'přečtená' => [['status' => 'read']],
]);

it('historie místnosti nese id zpráv: model má čím opravu označit', function () {
    $company = Companies::create('Hájek instalatérství');
    $first = Rooms::sms($company, '+420777123456', 'Kdy byste mohli přijet?');
    FakeModel::swap([ReplyTurns::call('Ozvu se zítra.'), ReplyTurns::checkPasses()]);
    Turns::run($company, (string) $first->roomId);
    Rooms::sms($company, '+420777123456', 'Takže to platí?');
    $model = FakeModel::swap([ReplyTurns::call(CORRECTION_TEXT), ReplyTurns::checkPasses()]);

    Turns::run($company, (string) $first->roomId);
    $history = Turns::roomHistoryOf($model->prompts()[0]);
    $sent = CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('room_id', $first->roomId)->where('author_kind', 'assistant')->orderBy('created_at')->orderBy('id')->value('id'));

    expect(array_column($history, 'author', 'id'))->toBe([(string) $first->messageId => 'customer', $sent => 'assistant']);
});

it('kontrola dostane zprávy, které Bára zákazníkovi poslala a které odešly, s id: pozná i opravu bez omluvy', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($company, '+420777123456', 'Kdy byste mohli přijet?')->roomId;
    $outbound = RecordingOutbound::write($company, $room);
    // Zprávy, které do vstupu nepatří, jsou v okně tahu (před posledním vstupem), jinak by test nic nehlídal.
    correctionMessage($company, $room, ['status' => 'queued']);
    correctionMessage($company, $room, ['status' => 'failed']);
    correctionMessage($company, $room, ['author_kind' => 'tradesman']);
    Rooms::sms($company, '+420777123456', 'Takže to platí?');
    $model = FakeModel::swap([ReplyTurns::call('Přijedeme v pátek.'), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);
    $said = ReplyTurns::checkInput(ReplyTurns::checkCalls($model)[0])['assistant_said'];

    expect(array_column($said, 'id'))->toBe([$outbound])
        ->and($said[0])->toMatchArray(['author' => 'assistant', 'body' => 'Ozvu se.'])
        ->and(array_keys($said[0]))->toContain('source', 'received_at');
});

it('místnost přesměrovaná přiřazením: kontrola dostane zprávy Báry z cílové místnosti', function () {
    $company = Companies::create('Hájek instalatérství');
    ['room' => $room, 'outbound' => $outbound] = correctionRoom($company);
    $source = CardAnswers::anonymousRoom($company);
    $person = (string) CompanyContext::run($company->id, fn () => RoomCustomer::of($room));
    $target = (string) CompanyActions::run($company, new AssignRoom($source, $person))->data['room_id'];
    $turn = new AssistantTurn((string) Str::uuid7(), $company->id, AssistantMode::Customer, RoomSubject::NAME, $source, null, null, 'test-1', CarbonImmutable::now());

    expect($target)->toBe($room)
        ->and(array_column(app(CheckFacts::class)->assistantSaidIn($turn, $source), 'id'))->toBe([$outbound]);
});

it('po schválení odejde oprava, kterou řemeslník na kartě viděl, s odkazem na původní zprávu, která zůstává beze změny', function () {
    $company = Companies::create('Hájek instalatérství');
    ['room' => $room, 'outbound' => $outbound] = correctionRoom($company);
    $original = (array) CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('id', $outbound)->first());
    FakeModel::swap([ReplyTurns::call(CORRECTION_TEXT, [correctsClaim($outbound)]), ReplyTurns::checkPasses()]);
    Turns::run($company, $room);
    $card = correctionCards($company)[0]->id;

    Proposals::answer($company, Proposals::tradesman($company), $card, ['decision' => 'approve']);
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);

    $correction = CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('room_id', $room)->where('body', CORRECTION_TEXT)->sole());
    $after = (array) CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('id', $outbound)->first());

    expect(Proposals::load($company, $card)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe(['Ozvu se.', ReplyTurns::PENDING_TEXT, CORRECTION_TEXT])
        ->and($correction->id)->not->toBe($outbound)
        ->and(json_decode($correction->claims, true))->toBe([correctsClaim($outbound)])
        ->and($correction->proposal_id)->toBe($card)
        ->and(array_intersect_key($after, array_flip(['body', 'status', 'claims', 'room_id'])))->toBe(array_intersect_key($original, array_flip(['body', 'status', 'claims', 'room_id'])));
});

it('zpráva mezi kartou a schválením neodešla: oprava neodejde a návrh selže s důvodem', function () {
    $company = Companies::create('Hájek instalatérství');
    ['room' => $room, 'outbound' => $outbound] = correctionRoom($company);
    FakeModel::swap([ReplyTurns::call(CORRECTION_TEXT, [correctsClaim($outbound)]), ReplyTurns::checkPasses()]);
    Turns::run($company, $room);
    $card = correctionCards($company)[0]->id;
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $outbound)->update(['status' => 'failed']);

    Proposals::answer($company, Proposals::tradesman($company), $card, ['decision' => 'approve']);
    app(EventConsumers::class)->run();
    $settled = CompanyContext::run($company->id, fn () => AssistantStep::query()->where('proposal_id', $card)->where('kind', 'discarded')->first());

    expect(Proposals::load($company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and($settled?->result['reason'])->toBe(ReplyClaims::CHANGED)
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe(['Ozvu se.', ReplyTurns::PENDING_TEXT]);
});

it('příchozí zpráva, zpráva řemeslníka, neodeslaná zpráva, zpráva jiné místnosti ani vymyšlené id oporu nedají: chyba bez kontroly a opravený pokus odejde', function (string $case) {
    $company = Companies::create('Hájek instalatérství');
    ['room' => $room, 'inbound' => $inbound] = correctionRoom($company);
    $messageId = match ($case) {
        'inbound' => $inbound,
        'other_room' => RecordingOutbound::write($company, correctionRoom($company, '+420777999888')['room']),
        'tradesman' => correctionMessage($company, $room, ['author_kind' => 'tradesman']),
        'made_up' => '0190a0a0-0000-7000-8000-000000000001',
        'not_uuid' => 'zpráva 1',
        default => correctionMessage($company, $room, ['status' => $case]),
    };
    BlindFake::knows($messageId, 'test chyby: zpráva, která oporu nedá (příchozí, řemeslníka, neodeslaná, jiné místnosti, vymyšlená); fake ji posílá schválně');
    $model = FakeModel::swap([
        ReplyTurns::call(CORRECTION_TEXT, [correctsClaim($messageId)]),
        ReplyTurns::call('Ano, platí to, ozvu se vám.', [], 'call_second'),
        ReplyTurns::checkPasses(),
        Reply::withText('Hotovo.'),
    ]);

    Turns::run($company, $room);

    expect(ReplyTurns::results($model)[0][0])->toStartWith('Tvrzení 1 nemá oporu, nic neodešlo. Oprav ho, nebo se na to zeptej řemeslníka.')
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(1)
        ->and(Turns::steps($company))->not->toContain('gate_decision:propose')
        ->and(correctionCards($company))->toBe([])
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toContain('Ano, platí to, ozvu se vám.')->not->toContain(CORRECTION_TEXT);
})->with([
    'příchozí zpráva místnosti' => 'inbound',
    'odeslaná zpráva řemeslníka' => 'tradesman',
    'zpráva Báry ve frontě' => 'queued',
    'vrácená řemeslníkem' => 'undone',
    'stažená dispečerem' => 'withdrawn',
    'neodeslaná, selhala' => 'failed',
    'odchozí zpráva jiné místnosti téže firmy' => 'other_room',
    'neexistující zpráva' => 'made_up',
    'id, které není UUID' => 'not_uuid',
]);

it('izolace firem: odchozí zpráva firmy B oporu nedá a model se nedozví nic víc než u vymyšleného id', function () {
    $a = Companies::create('Hájek instalatérství');
    $b = Companies::create('Malíři Brno');
    ['room' => $room] = correctionRoom($a);
    ['outbound' => $foreign, 'room' => $roomB] = correctionRoom($b);
    BlindFake::knows($foreign, 'test izolace: zpráva firmy B, kterou tah firmy A nemá odkud znát; fake ji posílá schválně');
    $model = FakeModel::swap([
        ReplyTurns::call(CORRECTION_TEXT, [correctsClaim($foreign)]),
        ReplyTurns::call('Ano, platí to, ozvu se vám.', [], 'call_second'),
        ReplyTurns::checkPasses(),
        Reply::withText('Hotovo.'),
    ]);

    Turns::run($a, $room);

    expect(ReplyTurns::results($model)[0][0])->toStartWith('Tvrzení 1 nemá oporu, nic neodešlo. Oprav ho, nebo se na to zeptej řemeslníka.')
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0]))->toBe([])
        ->and(correctionProposals($a))->toBe([])
        ->and(correctionProposals($b))->toBe([])
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Ozvu se.', 'Ano, platí to, ozvu se vám.'])
        ->and(array_column(Turns::outbound($b, $roomB), 'body'))->toBe(['Ozvu se.']);
});

it('tah bez člověka oporu nedá ani u zprávy místnosti bez člověka: dva `null` se nerovnají', function () {
    $company = Companies::create('Hájek instalatérství');
    ['room' => $room, 'outbound' => $outbound] = correctionRoom($company);
    DB::connection(Connections::OWNER)->table('rooms')->where('id', $room)->update(['person_id' => null]);

    $support = CompanyContext::run($company->id, fn () => (new CorrectsMessageClaim)->support(correctsClaim($outbound), new ScriptContent([], [], [], [], [])));

    expect($support)->toBeNull();
});
