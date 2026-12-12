<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\DraftCustomerMessage\DraftCustomerMessageTool;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\SettlementOutcome;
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
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Kanál na přání zákazníka nebo řemeslníka (#1593, story #37 UC-5): model určí kanál z věty a pošle ho v poli `channel`,
 * kód ho ověří proti nabídce kanálů, kterými jde člověku teď napsat, a zpráva odejde jím. Nedosažitelný kanál je
 * odmítnutí s důvodem, ne tiché přepnutí. E-mail doručí jen testovací odeslání (`Outbound::registerTestModules()`);
 * bez něj e-mail, stejně jako telefon, nedojde.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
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

/** @return list<object> karty schválení firmy */
function wishCards(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'approval')->orderBy('created_at')->orderBy('id')->get()->all());
}

it('zákazník: „pište mi na mail“ a e-mailem jde psát: odpověď odejde e-mailem, další bez přání zase SMS', function () {
    Outbound::registerTestModules();
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    FakeModel::swap([ReplyTurns::call('Pošlu vám to mailem.', channel: 'email'), ReplyTurns::checkPasses()]);

    Turns::run($a, $room);
    Rooms::sms($a, '+420777123456', 'A ještě jedna věc.');
    FakeModel::swap([ReplyTurns::call('Jakou?'), ReplyTurns::checkPasses()]);
    Turns::run($a, $room);

    expect(Turns::outbound($a, $room))->toBe([['channel' => 'email', 'body' => 'Pošlu vám to mailem.'], ['channel' => 'sms', 'body' => 'Jakou?']]);
});

it('zákazník chce kanál, kudy teď zpráva nedojde: model dostane důvod, nic tudy neodejde, zeptá se výchozím kanálem', function (string $channel, string $reason) {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([ReplyTurns::call('Pošlu vám to.', channel: $channel), ReplyTurns::call('Na jakou adresu vám to mám poslat?', id: 'call_ask'), ReplyTurns::checkPasses()]);

    Turns::run($a, $room);
    [$refusal, $isError] = ReplyTurns::results($model)[0];

    expect($refusal)->toContain($reason.' teď zpráva nedojde: buď na to není zapsaný kontakt, nebo tudy zprávy neodcházejí. Nic neodešlo. Jde to jen: SMS. '.ReplyCustomerTool::OTHER_CHANNEL)
        ->and($isError)->toBeTrue()
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(1)
        ->and(Turns::outbound($a, $room))->toBe([['channel' => 'sms', 'body' => 'Na jakou adresu vám to mám poslat?']]);
})->with(['e-mail bez odeslání' => ['email', 'E-mailem'], 'telefon' => ['phone', 'Telefonem']]);

it('odpověď na kartě nese kanál na přání a ukáže ho; po schválení odejde jím', function () {
    Outbound::registerTestModules();
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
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
    Outbound::at('2026-11-09 10:00');
    $scene = Appointments::scene();
    People::create($scene->company, 'Jana Nováková', '+420777555444');
    $room = (string) Rooms::sms($scene->company, '+420777555444', 'Kdy dorazíte?')->roomId;
    wishDrain();

    // Tvrzení ukazuje na zprávu řemeslníka, která vznikne až v `ask()`: volání se skládá, až ho model pošle.
    $call = fn () => Reply::withToolCall(DraftCustomerMessageTool::NAME, ['name' => 'Jana Nováková', 'text' => 'Přijdu později.', 'channel' => 'email', 'claims' => TradesmanTurns::saidClaims($scene)], id: 'call_draft');
    TradesmanTurns::ask($scene, 'Napiš Novákové e-mailem, že přijdu později.', [$call, ReplyTurns::checkPasses(), Reply::withText('Máš to na kartě.')]);
    wishDrain();
    [$card] = wishCards($scene->company);
    $payload = json_decode($card->payload, true);

    expect($payload['text'])->toBe('Komu: Jana Nováková, +420 777 555 444, e-mailem. Napsala bych takhle. Můžu to poslat?')
        ->and($payload['command']['input']['channel'])->toBe('email');

    Proposals::answer($scene->company, $scene->workerId, $card->id, ['decision' => 'approve']);
    wishDrain();

    expect(Turns::outbound($scene->company, $room))->toBe([['channel' => 'email', 'body' => 'Přijdu později.']]);
});

it('řemeslník chce kanál, kudy zpráva nedojde: karta nevznikne a Bára dostane důvod', function () {
    TradesmanTurns::install();
    Outbound::at('2026-11-09 10:00');
    $scene = Appointments::scene();
    People::create($scene->company, 'Jana Nováková', '+420777555444');
    Rooms::sms($scene->company, '+420777555444', 'Kdy dorazíte?');
    wishDrain();

    $call = Reply::withToolCall(DraftCustomerMessageTool::NAME, ['name' => 'Jana Nováková', 'text' => 'Přijdu později.', 'channel' => 'phone', 'claims' => TradesmanTurns::saidClaims($scene)], id: 'call_draft');
    $model = TradesmanTurns::ask($scene, 'Zavolej Novákové, že přijdu později.', [$call, Reply::withText('Zavolat jí neumím.')]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith('Telefonem teď zpráva nedojde: buď na to není zapsaný kontakt, nebo tudy zprávy neodcházejí. Nic neodešlo. Jde to jen: SMS. '.DraftCustomerMessageTool::OTHER_CHANNEL)
        ->and(wishCards($scene->company))->toBe([]);
});
