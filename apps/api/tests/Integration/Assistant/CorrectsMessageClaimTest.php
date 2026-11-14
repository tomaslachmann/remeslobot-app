<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\CorrectsMessage\CorrectsMessageClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Price\PriceClaim;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Tvrzení `corrects_message` přes šev tahu s fake modelem (#633, návrh §2.2 `corrects_message_id`):
 * oporu dá jen odchozí zpráva místnosti zákazníka tahu a oprava jde vždy ke schválení (#84), i když
 * by stejná odpověď bez opravy odešla sama. Omluvu a zobrazení opravy řeší #84. Kartu podrobně
 * hlídá `ReplyCardTest` (#630).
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
 * její odchozí a příchozí zprávu.
 *
 * @return array{room: string, outbound: string, inbound: string}
 */
function correctionRoom(Company $company, string $phone = '+420777123456'): array
{
    $room = (string) Rooms::sms($company, $phone, 'Kdy byste mohli přijet?')->roomId;
    $outbound = RecordingOutbound::write($company, $room);
    $inbound = (string) Rooms::sms($company, $phone, 'Takže to platí?')->messageId;

    return ['room' => $room, 'outbound' => $outbound, 'inbound' => $inbound];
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
        ->and(Turns::all($company)[0]->state)->toBe('done')
        ->and(Turns::handoffs($company))->toBe([]);

    if (! $corrects) {
        expect(Turns::steps($company))->not->toContain('gate_decision:propose')
            ->and($cards)->toBe([])
            ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe(['Ozvu se.', CORRECTION_TEXT]);

        return;
    }
    $reply = json_decode($cards[0]->payload, true)['command']['input']['reply'];

    expect(Turns::steps($company))->toContain('gate_decision:propose')
        ->and(GrantedAreas::$asked)->toContain(CorrectsMessageClaim::class)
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
        ->and(GrantedAreas::$asked)->toContain(PriceClaim::class, CorrectsMessageClaim::class)
        ->and(correctionCards($company))->toHaveCount(1)
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe(['Ozvu se.', ReplyTurns::PENDING_TEXT]);
});

it('po schválení odejde oprava, kterou řemeslník na kartě viděl', function () {
    $company = Companies::create('Hájek instalatérství');
    ['room' => $room, 'outbound' => $outbound] = correctionRoom($company);
    FakeModel::swap([ReplyTurns::call(CORRECTION_TEXT, [correctsClaim($outbound)]), ReplyTurns::checkPasses()]);
    Turns::run($company, $room);
    $card = correctionCards($company)[0]->id;

    Proposals::answer($company, Proposals::tradesman($company), $card, ['decision' => 'approve']);
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);

    expect(Proposals::load($company, $card)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe(['Ozvu se.', ReplyTurns::PENDING_TEXT, CORRECTION_TEXT]);
});

it('příchozí zpráva, zpráva jiné místnosti ani vymyšlené id oporu nedají: chyba bez kontroly a opravený pokus odejde', function (string $case) {
    $company = Companies::create('Hájek instalatérství');
    ['room' => $room, 'inbound' => $inbound] = correctionRoom($company);
    $messageId = match ($case) {
        'inbound' => $inbound,
        'other_room' => RecordingOutbound::write($company, correctionRoom($company, '+420777999888')['room']),
        'made_up' => '0190a0a0-0000-7000-8000-000000000001',
        default => 'zpráva 1',
    };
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
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe(['Ozvu se.', 'Ano, platí to, ozvu se vám.']);
})->with([
    'příchozí zpráva místnosti' => 'inbound',
    'odchozí zpráva jiné místnosti téže firmy' => 'other_room',
    'neexistující zpráva' => 'made_up',
    'id, které není UUID' => 'not_uuid',
]);

it('izolace firem: odchozí zpráva firmy B oporu nedá a model se nedozví nic víc než u vymyšleného id', function () {
    $a = Companies::create('Hájek instalatérství');
    $b = Companies::create('Malíři Brno');
    ['room' => $room] = correctionRoom($a);
    ['outbound' => $foreign, 'room' => $roomB] = correctionRoom($b);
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
