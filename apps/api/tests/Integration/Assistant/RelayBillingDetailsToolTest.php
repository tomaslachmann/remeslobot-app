<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Tools\RelayBillingDetails\RelayBillingDetailsTool;
use App\Domain\BusinessRegister\RegisterRejected;
use App\Domain\People\Actions\SetPersonBillingDetails;
use App\Domain\Proposals\Commands\SetPersonBillingDetails\SetPersonBillingDetailsCommand;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\Businesses;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Fakturační údaje od zákazníka `relay_billing_details` (#1564, story #1562 UC-5) přes šev tahu zákazníka s fake modelem
 * a fake registrem firem. Zákazník napíše, na co mu fakturovat; řemeslník dostane kartu `set_person_billing_details`
 * s větou o původu a bez jeho souhlasu se nic nezapíše. Člověk je vždy zákazník místnosti tahu. Pravidla údajů (tvar
 * IČO a DIČ, nahrazení celých, konflikt verze) testuje `PersonBillingDetailsTest`, kartu řemeslníka
 * `ProposeBillingDetailsToolTest`.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->company = Companies::create('Hájek instalatérství');
    $this->novak = People::create($this->company, 'Jan Novák', '+420602111222');
    $this->room = (string) Rooms::sms($this->company, '+420602111222', 'Fakturujte mi to prosím na firmu.')->roomId;
});

afterEach(fn () => Turns::repairInserts());

const RELAY_ADDRESS = ['street' => 'Lipová', 'building_number' => '1522/53a', 'city' => 'Hradec Králové', 'postal_code' => '50002', 'country' => 'CZ'];

const RELAY_CARD = 'Zapsat fakturační údaje? Komu: Jan Novák, +420 602 111 222. Údaje: ';

/** Tah zákazníka: model zavolá nástroj se vstupem `$input`, pak odpoví a kontrola projde. */
function relayTurn(string $company, string $room, array $input, string $id = 'call_billing'): FakeModel
{
    $model = FakeModel::swap([Reply::withToolCall(RelayBillingDetailsTool::NAME, $input, id: $id), ReplyTurns::call('Předala jsem to, děkuji.'), ReplyTurns::checkPasses()]);
    Turns::run(Companies::find($company), $room);
    Turns::drainEvents();

    return $model;
}

/** @return array{0: string, 1: bool} výsledek nástroje pro model bez poznámky o zbývajících voláních */
function relayResult(FakeModel $model): array
{
    [$text, $error] = ReplyTurns::results($model)[0];

    return [explode("\n\nV tomto tahu", $text)[0], $error];
}

/** @return list<array{id: string, status: string, subject: string, text: string, input: array<string, mixed>}> */
function relayCards(string $company): array
{
    return CompanyContext::run($company, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [SetPersonBillingDetailsCommand::NAME])->orderBy('created_at')->orderBy('id')->get()
        ->map(function (object $card) {
            $payload = json_decode($card->payload, true);

            return ['id' => $card->id, 'status' => $card->status, 'subject' => "{$card->subject_type}:{$card->subject_id}", 'text' => $payload['text'], 'input' => $payload['command']['input']];
        })->all());
}

it('IČO z registru: karta řemeslníkovi v místnosti nese údaje z registru a větu o původu, nic se nezapíše', function () {
    Businesses::fake()->add(Businesses::prague());
    $version = People::load($this->company, $this->novak)['person']->version;

    $model = relayTurn($this->company->id, $this->room, ['billing_name' => 'Novák stavby', 'address' => RELAY_ADDRESS, 'ico' => Businesses::PRAGUE]);
    [$card] = relayCards($this->company->id);

    expect(relayResult($model))->toBe([RelayBillingDetailsTool::HANDED_OVER, false])
        ->and($card['status'])->toBe('pending')
        ->and($card['subject'])->toBe("room:{$this->room}")
        ->and($card['text'])->toBe(RELAY_CARD.'Jan Zkušební, Zkušební 1522/53a, 16200 Praha 6, CZ, IČO 08812349, DIČ CZ7801011234. '.RelayBillingDetailsTool::FROM_REGISTER)
        ->and($card['input'])->toEqual([
            'person_id' => $this->novak, 'expected_version' => $version, 'name' => 'Jan Zkušební',
            'street' => 'Zkušební', 'building_number' => '1522/53a', 'city' => 'Praha 6', 'postal_code' => '16200', 'country' => 'CZ',
            'ico' => '08812349', 'dic' => 'CZ7801011234', 'note' => RelayBillingDetailsTool::FROM_REGISTER,
        ])
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('action_invocations')->where('command_type', SetPersonBillingDetails::class)->count()))->toBe(0);
});

it('IČO, které registr převzít nedá, jde na kartu, jak ho zákazník napsal, s důvodem', function (Closure $register, string $reason) {
    $register();

    relayTurn($this->company->id, $this->room, ['billing_name' => 'Novák stavby s.r.o.', 'address' => RELAY_ADDRESS, 'ico' => Businesses::LHOTA]);

    expect(array_column(relayCards($this->company->id), 'text'))->toBe([
        RELAY_CARD.'Novák stavby s.r.o., Lipová 1522/53a, 50002 Hradec Králové, CZ, IČO 11111119. '.RelayBillingDetailsTool::AS_TOLD[$reason],
    ]);
})->with([
    'registr IČO nevede' => [fn () => Businesses::fake(), RegisterRejected::NOT_FOUND],
    'registr neodpovídá' => [fn () => Businesses::fake()->unavailable(), RegisterRejected::UNAVAILABLE],
]);

it('bez IČO jde na kartu, co zákazník napsal, a registr se neptá', function () {
    $register = Businesses::fake();

    relayTurn($this->company->id, $this->room, ['billing_name' => 'Jan Novák', 'address' => RELAY_ADDRESS]);

    expect(array_column(relayCards($this->company->id), 'text'))->toBe([RELAY_CARD.'Jan Novák, Lipová 1522/53a, 50002 Hradec Králové, CZ. '.RelayBillingDetailsTool::FROM_CUSTOMER])
        ->and($register->queries())->toBe([]);
});

it('neplatné IČO nebo nic: nic se nepředá a Bára se zákazníka zeptá znovu', function (array $input, string $said) {
    $model = relayTurn($this->company->id, $this->room, $input);

    expect(relayResult($model))->toBe([$said, true])
        ->and(relayCards($this->company->id))->toBe([]);
})->with([
    'neplatné IČO' => [['billing_name' => 'Novák stavby', 'ico' => '12345678'], 'Nic se nepředalo: IČO nemá osm číslic se správnou kontrolní číslicí. Zeptej se zákazníka znovu, nic nedomýšlej.'],
    'bez údajů' => [[], RelayBillingDetailsTool::NOTHING_TOLD],
]);

it('místnost bez člověka: nic, registr se neptá a Bára předá řemeslníkovi', function () {
    $register = Businesses::fake();
    $room = (string) Rooms::sms($this->company, null, 'Fakturujte na Novák stavby.')->roomId;

    $model = relayTurn($this->company->id, $room, ['ico' => Businesses::PRAGUE]);

    expect(relayResult($model))->toBe([RelayBillingDetailsTool::NO_CUSTOMER, true])
        ->and(relayCards($this->company->id))->toBe([])
        ->and($register->queries())->toBe([]);
});

it('čekající karta téhož člověka: nová ji nahradí a zákazník dostane stejný výsledek', function () {
    relayTurn($this->company->id, $this->room, ['billing_name' => 'Jan Novák', 'address' => RELAY_ADDRESS]);
    Rooms::sms($this->company, '+420602111222', 'Vlastně na firmu Novák stavby.');
    $model = relayTurn($this->company->id, $this->room, ['billing_name' => 'Novák stavby', 'address' => RELAY_ADDRESS], 'call_billing_2');

    expect(relayResult($model))->toBe([RelayBillingDetailsTool::HANDED_OVER, false])
        ->and(array_column(relayCards($this->company->id), 'status'))->toBe(['withdrawn', 'pending']);
});

it('po souhlasu řemeslníka zapíše údaje SetPersonBillingDetails za něj', function () {
    Businesses::fake()->add(Businesses::prague());
    relayTurn($this->company->id, $this->room, ['ico' => Businesses::PRAGUE]);
    $tradesman = Proposals::tradesman($this->company);

    expect(Proposals::answer($this->company, $tradesman, relayCards($this->company->id)[0]['id'], ['decision' => 'approve'])->ok())->toBeTrue();
    Turns::drainEvents();

    expect(People::load($this->company, $this->novak)['person']->only(['billing_name', 'billing_city', 'ico', 'dic']))
        ->toBe(['billing_name' => 'Jan Zkušební', 'billing_city' => 'Praha 6', 'ico' => '08812349', 'dic' => 'CZ7801011234']);
});

it('kontrola odpovědi ví, že řemeslník údaje dostal, a „předala jsem to“ opře', function () {
    $model = relayTurn($this->company->id, $this->room, ['billing_name' => 'Jan Novák', 'address' => RELAY_ADDRESS]);

    $facts = array_values(array_filter(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0]), fn (array $claim) => $claim['kind'] === ClaimCheck::REACHED_TRADESMAN));

    expect($facts)->toBe([['kind' => ClaimCheck::REACHED_TRADESMAN, 'content' => ['event' => RelayBillingDetailsTool::REACHED]]])
        ->and(array_column(Turns::outbound($this->company, $this->room), 'body'))->toBe(['Předala jsem to, děkuji.']);
});
