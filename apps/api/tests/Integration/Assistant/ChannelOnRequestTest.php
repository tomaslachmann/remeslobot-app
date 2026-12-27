<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteCustomerScene;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Kanál na přání zákazníka nebo řemeslníka (#1593, story #37 UC-5): model určí kanál z věty a pošle ho v poli `channel`,
 * kód ho ověří proti nabídce kanálů, kterými jde člověku teď napsat, a zpráva odejde jím. Nedosažitelný kanál je
 * odmítnutí s důvodem, ne tiché přepnutí. E-mail dojde jen člověku se zapsanou adresou (#244); výsledek odeslání řídí
 * testovací odeslání (`Outbound::registerTestModules()`). Telefon zprávu psaně nedoručí.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

function wishDrain(): void
{
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);
}

/**
 * Firma s místností zákazníka, který psal SMS, pro zákaznický tah. Testovací moduly tahů jen tady: nahradí režim
 * řemeslníka testovacím, v jehož tahu by nástroj řemeslníka místnost člověku nezaložil.
 *
 * @return array{0: Company, 1: string}
 */
function wishShop(): array
{
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $a = Companies::create('Hájek instalatérství');

    return [$a, ReplyTurns::room($a)];
}

/** Jana Nováková se zapsaným číslem i e-mailem; vrátí její ID. */
function wishJana(Company $company): string
{
    $identifiers = [['type' => 'phone', 'value' => '+420777555444'], ['type' => 'email', 'value' => 'jana.novakova@example.cz']];

    return (string) People::run($company, new CreatePerson('Jana Nováková', roles: [PersonRole::Customer], identifiers: $identifiers))->data['person_id'];
}

const WISH_TEXT = 'Pan Hájek přijde později.';

/**
 * Bára dostane od řemeslníka „napiš Novákové e-mailem“ a při dohodě o zprávách „zeptej se“ připraví zprávu e-mailem ke
 * schválení (#2064: jeden nástroj, `write_customer`). E-mailem ji zatím nic nezačalo, takže první volání vrátí větu
 * o představení ({@see OpeningCheck}) a druhé jde ke kontrole.
 */
function wishTradesmanEmail(Appointments $scene): void
{
    WriteCustomerScene::asks($scene);
    $write = fn (string $id) => WriteCustomerScene::write($scene, ['name' => 'Jana Nováková', 'text' => WISH_TEXT, 'channel' => 'email'], $id);
    TradesmanTurns::ask($scene, 'Napiš Novákové e-mailem, že přijdu později.', [$write('call_1'), $write('call_2'), ReplyTurns::checkPasses(), Reply::withText('Mám to nachystané.')]);
    wishDrain();
}

/** @return list<object> karty schválení firmy */
function wishCards(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'approval')->orderBy('created_at')->orderBy('id')->get()->all());
}

it('zákazník: „pište mi na mail“ a e-mailem jde psát: odpověď odejde e-mailem, další bez přání zase SMS', function () {
    [$a, $room] = wishShop();
    Outbound::registerTestModules();
    FakeModel::swap([ReplyTurns::call('Pošlu vám to mailem.', channel: 'email'), ReplyTurns::checkPasses()]);

    Turns::run($a, $room);
    Rooms::sms($a, '+420777123456', 'A ještě jedna věc.');
    FakeModel::swap([ReplyTurns::call('Jakou?'), ReplyTurns::checkPasses()]);
    Turns::run($a, $room);

    expect(Turns::outbound($a, $room))->toBe([['channel' => 'email', 'body' => 'Pošlu vám to mailem.'], ['channel' => 'sms', 'body' => 'Jakou?']]);
});

it('zákazník chce kanál, kudy teď zpráva nedojde: model dostane důvod, nic tudy neodejde, zeptá se výchozím kanálem', function (string $channel, string $reason, Closure $setup) {
    [$a, $room] = wishShop();
    $setup();
    $model = FakeModel::swap([ReplyTurns::call('Pošlu vám to.', channel: $channel), ReplyTurns::call('Na jakou adresu vám to mám poslat?', id: 'call_ask'), ReplyTurns::checkPasses()]);

    Turns::run($a, $room);
    [$refusal, $isError] = ReplyTurns::results($model)[0];

    expect($refusal)->toContain($reason.' teď zpráva nedojde: buď na to není zapsaný kontakt, nebo tudy zprávy neodcházejí. Nic neodešlo. Jde to jen: SMS. '.ReplyCustomerTool::OTHER_CHANNEL)
        ->and($isError)->toBeTrue()
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(1)
        ->and(Turns::outbound($a, $room))->toBe([['channel' => 'sms', 'body' => 'Na jakou adresu vám to mám poslat?']]);
})->with([
    'e-mail bez zapsané adresy' => ['email', 'E-mailem', fn () => null],
    'e-mail nezapsaný: odeslání je, kontakt ne' => ['email', 'E-mailem', function () {
        Outbound::registerTestModules();
        TestTransport::$reaches = false;
    }],
    'telefon' => ['phone', 'Telefonem', fn () => null],
]);

it('neznámé jméno kanálu (jména rozlišují velikost písmen): model dostane jména kanálů z registru a pošle správné', function () {
    [$a, $room] = wishShop();
    $model = FakeModel::swap([ReplyTurns::call('Pošlu vám to esemeskou.', channel: 'SMS'), ReplyTurns::call('Pošlu vám to esemeskou.', id: 'call_retry', channel: 'sms'), ReplyTurns::checkPasses()]);

    Turns::run($a, $room);
    [$refusal, $isError] = ReplyTurns::results($model)[0];

    expect($refusal)->toContain('Kanál „SMS“ neexistuje, nic neodešlo. Pošli jméno kanálu přesně, jedno z: '.implode(', ', app(Channels::class)->names()).'.')
        ->and($refusal)->not->toContain('teď zpráva nedojde')
        ->and($isError)->toBeTrue()
        ->and(Turns::outbound($a, $room))->toBe([['channel' => 'sms', 'body' => 'Pošlu vám to esemeskou.']]);
});

it('kanál na přání přestal jít mezi kontrolou a odesláním: odpověď jím neodejde, hranice ji odmítne', function () {
    [$a, $room] = wishShop();
    Outbound::registerTestModules();
    FakeModel::swap([ReplyTurns::call('Pošlu vám to mailem.', channel: 'email'), function () {
        TestTransport::$reaches = false;

        return ReplyTurns::checkPasses();
    }]);

    Turns::run($a, $room);

    expect(array_column(Turns::outbound($a, $room), 'channel'))->not->toContain('email');
});

it('odpověď na kartě nese kanál na přání a ukáže ho; po schválení odejde jím', function () {
    [$a, $room] = wishShop();
    Outbound::registerTestModules();
    Outbound::silent($a, (string) CompanyContext::run($a->id, fn () => RoomCustomer::of($room)));
    FakeModel::swap([ReplyTurns::call('Fotku pošlete sem.', channel: 'email'), ReplyTurns::checkPasses()]);

    Turns::run($a, $room);
    [$card] = wishCards($a);
    $payload = json_decode($card->payload, true);

    expect($payload['text'])->toBe('Zákazníkovi bych e-mailem odpověděla takhle. Můžu to poslat?')
        ->and($payload['command']['input']['channel'])->toBe('email');

    Proposals::answer($a, Proposals::tradesman($a), $card->id, ['decision' => 'approve']);
    wishDrain();

    expect(Proposals::load($a, $card->id)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(Turns::outbound($a, $room)[1])->toBe(['channel' => 'email', 'body' => 'Fotku pošlete sem.']);
});

it('řemeslník: „pošli jí to e-mailem“: karta ukáže kanál a po schválení zpráva odejde jím', function () {
    TradesmanTurns::install();
    Outbound::registerTestModules();
    TestTransport::$address = 'jana.novakova@example.cz';
    Outbound::at('2026-11-09 10:00');
    $scene = Appointments::scene();
    wishJana($scene->company);
    $room = (string) Rooms::sms($scene->company, '+420777555444', 'Kdy dorazíte?')->roomId;
    wishDrain();

    wishTradesmanEmail($scene);
    [$card] = wishCards($scene->company);
    $payload = json_decode($card->payload, true);

    expect($payload['text'])->toBe('Komu: Jana Nováková, jana.novakova@example.cz, e-mailem. Napsala bych takhle. Můžu to poslat?'.WriteCustomerScene::ASKED)
        ->and($payload['command']['input']['channel'])->toBe('email');

    Proposals::answer($scene->company, $scene->workerId, $card->id, ['decision' => 'approve']);
    wishDrain();
    $sent = Turns::outbound($scene->company, $room);

    expect(array_column($sent, 'channel'))->toBe(['email'])
        ->and($sent[0]['body'])->toEndWith(WISH_TEXT);
});

it('řemeslník chce kanál, kudy zpráva nedojde: nic nevznikne a Bára dostane důvod', function () {
    TradesmanTurns::install();
    Outbound::at('2026-11-09 10:00');
    $scene = Appointments::scene();
    People::create($scene->company, 'Jana Nováková', '+420777555444');
    Rooms::sms($scene->company, '+420777555444', 'Kdy dorazíte?');
    wishDrain();

    $call = WriteCustomerScene::write($scene, ['name' => 'Jana Nováková', 'text' => WISH_TEXT, 'channel' => 'phone']);
    $model = TradesmanTurns::ask($scene, 'Zavolej Novákové, že přijdu později.', [$call, Reply::withText('Zavolat jí neumím.')]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith('Telefonem teď zpráva nedojde: buď na to není zapsaný kontakt, nebo tudy zprávy neodcházejí. Nic neodešlo. Jde to jen: SMS. '.WriteCustomerTool::OTHER_CHANNEL)
        ->and(wishCards($scene->company))->toBe([]);
});

it('řemeslník píše e-mailem člověku, který ještě nenapsal (#1926): karta mu založí místnost a první zpráva odejde e-mailem', function () {
    TradesmanTurns::install();
    Outbound::registerTestModules();
    Outbound::at('2026-11-09 10:00');
    $scene = Appointments::scene();
    $jana = wishJana($scene->company);
    wishDrain();

    wishTradesmanEmail($scene);
    [$card] = wishCards($scene->company);
    Proposals::answer($scene->company, $scene->workerId, $card->id, ['decision' => 'approve']);
    wishDrain();
    $room = (string) CompanyContext::run($scene->company->id, fn () => RoomCustomer::roomIdOfPerson($jana));

    $sent = Turns::outbound($scene->company, $room);

    // Zpráva je Bářina (zakladatel 17. 12. 2026: „Vždy Bářina“): podpis řemeslníka na konci nenese.
    expect(Proposals::load($scene->company, $card->id)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(array_column($sent, 'channel'))->toBe(['email'])
        ->and($sent[0]['body'])->toEndWith(WISH_TEXT);
});

it('kanál z karty při schválení přestal jít: zpráva jím neodejde ani jinudy a karta skončí nezdarem', function () {
    [$a, $room] = wishShop();
    Outbound::registerTestModules();
    Outbound::silent($a, (string) CompanyContext::run($a->id, fn () => RoomCustomer::of($room)));
    FakeModel::swap([ReplyTurns::call('Fotku pošlete sem.', channel: 'email'), ReplyTurns::checkPasses()]);
    Turns::run($a, $room);
    [$card] = wishCards($a);
    $before = Turns::outbound($a, $room);

    TestTransport::$reaches = false;
    Proposals::answer($a, Proposals::tradesman($a), $card->id, ['decision' => 'approve']);
    wishDrain();

    expect(Proposals::load($a, $card->id)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(Turns::outbound($a, $room))->toBe($before);
});
