<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Tools\RelayBillingDetails\RelayBillingDetailsTool;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\BusinessRegister\RegisteredBusiness;
use App\Domain\BusinessRegister\RegisterRejected;
use App\Domain\People\Actions\SetPersonBillingDetails;
use App\Domain\People\Actions\SetSignedPersonBillingDetails;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\SetPersonBillingDetails\SetPersonBillingDetailsCommand;
use App\Domain\Proposals\Proposal;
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
use Tests\Support\CompanyActions;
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

/** Věta o původu, když registr přepsal název a adresu, které zákazník napsal jinak (review #1939 L3). */
const RELAY_FROM_REGISTER = RelayBillingDetailsTool::FROM_REGISTER.' Zákazník napsal jinak: Novák stavby, Lipová 1522/53a, 50002 Hradec Králové, CZ.';

/** Tah zákazníka: model zavolá nástroj se vstupem `$input`, pak odpoví a kontrola projde. */
function relayTurn(string $company, string $room, array $input, string $id = 'call_billing'): FakeModel
{
    $model = FakeModel::swap([Reply::withToolCall(RelayBillingDetailsTool::NAME, $input, id: $id), ReplyTurns::call('Předala jsem to, děkuji.'), ReplyTurns::checkPasses()]);
    Turns::run(Companies::find($company), $room);
    Turns::drainEvents();

    return $model;
}

/**
 * Výsledek nástroje, jak ho dostal model v posledním volání tahu, bez poznámky o zbývajících voláních. Čte prompt přímo,
 * ne přes `ReplyTurns::results()`, který větu o id karty odstraní: zákaznický model id karty dostat nesmí (review #1939 S1).
 *
 * @return array{0: string, 1: bool}
 */
function relayResult(FakeModel $model): array
{
    $prompts = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN));
    $results = array_merge(...array_map(fn ($message) => array_values(array_filter($message->content, fn ($block) => $block instanceof ToolResult)), end($prompts)->messages));

    return [explode("\n\nV tomto tahu", $results[0]->content)[0], $results[0]->isError];
}

/**
 * Počítadlo dotazů do fake registru (podle IČO i jménem); `queries()` fake registru zná jen dotazy jménem.
 *
 * @return ArrayObject<int, true>
 */
function relayLookups(): ArrayObject
{
    $lookups = new ArrayObject;
    Businesses::fake()->onLookup(fn () => $lookups->append(true));

    return $lookups;
}

/** Uložené fakturační údaje Nováka, jak je zapsal řemeslník. */
function relayStored(object $test): void
{
    $version = People::load($test->company, $test->novak)['person']->version;
    CompanyActions::run($test->company, SetPersonBillingDetails::withoutSignature($test->novak, 'Stavby Lipová s.r.o.', new BusinessAddress('Lipová', '1522/53a', 'Hradec Králové', '50002', 'CZ'), Businesses::PRAGUE, 'CZ7801011234', $version));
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
        ->and($card['text'])->toBe(RELAY_CARD.'Jan Zkušební, Zkušební 1522/53a, 16200 Praha 6, CZ, IČO 08812349, DIČ CZ7801011234. '.RELAY_FROM_REGISTER)
        ->and($card['input'])->toEqual([
            'person_id' => $this->novak, 'expected_version' => $version, 'name' => 'Jan Zkušební',
            'street' => 'Zkušební', 'building_number' => '1522/53a', 'city' => 'Praha 6', 'postal_code' => '16200', 'country' => 'CZ',
            'ico' => '08812349', 'dic' => 'CZ7801011234', 'note' => RELAY_FROM_REGISTER,
        ])
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('action_invocations')->whereIn('command_type', [SetPersonBillingDetails::class, SetSignedPersonBillingDetails::class])->count()))->toBe(0);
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
    'firma zanikla' => [function () {
        $lhota = Businesses::lhota();
        Businesses::fake()->add(new RegisteredBusiness($lhota->ico, $lhota->name, $lhota->dic, $lhota->vatPayer, $lhota->address, $lhota->legalForm, $lhota->establishedOn, '2020-06-30'));
    }, RegisterRejected::CEASED],
]);

it('bez IČO jde na kartu, co zákazník napsal, a registr se neptá', function () {
    $lookups = relayLookups();

    relayTurn($this->company->id, $this->room, ['billing_name' => 'Jan Novák', 'address' => RELAY_ADDRESS]);

    expect(array_column(relayCards($this->company->id), 'text'))->toBe([RELAY_CARD.'Jan Novák, Lipová 1522/53a, 50002 Hradec Králové, CZ. '.RelayBillingDetailsTool::FROM_CUSTOMER])
        ->and($lookups->count())->toBe(0);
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
    $lookups = relayLookups();
    $room = (string) Rooms::sms($this->company, null, 'Fakturujte na Novák stavby.')->roomId;

    $model = relayTurn($this->company->id, $room, ['ico' => Businesses::PRAGUE]);

    expect(relayResult($model))->toBe([RelayBillingDetailsTool::NO_CUSTOMER, true])
        ->and(relayCards($this->company->id))->toBe([])
        ->and($lookups->count())->toBe(0);
});

it('čekající karta téhož člověka: nová ji nahradí a zákazník dostane stejný výsledek', function () {
    relayTurn($this->company->id, $this->room, ['billing_name' => 'Jan Novák', 'address' => RELAY_ADDRESS]);
    Rooms::sms($this->company, '+420602111222', 'Vlastně na firmu Novák stavby.');
    $model = relayTurn($this->company->id, $this->room, ['billing_name' => 'Novák stavby', 'address' => RELAY_ADDRESS], 'call_billing_2');

    expect(relayResult($model))->toBe([RelayBillingDetailsTool::HANDED_OVER, false])
        ->and(array_column(relayCards($this->company->id), 'status'))->toBe(['withdrawn', 'pending']);
});

it('po podepsaném souhlasu řemeslníka zapíše údaje za něj', function () {
    Businesses::fake()->add(Businesses::prague());
    relayTurn($this->company->id, $this->room, ['ico' => Businesses::PRAGUE]);
    $tradesman = Proposals::tradesman($this->company);

    expect(Proposals::approveSigned($this->company, $tradesman, relayCards($this->company->id)[0]['id'])->ok())->toBeTrue();
    Turns::drainEvents();

    expect(People::load($this->company, $this->novak)['person']->only(['billing_name', 'billing_city', 'ico', 'dic']))
        ->toBe(['billing_name' => 'Jan Zkušební', 'billing_city' => 'Praha 6', 'ico' => '08812349', 'dic' => 'CZ7801011234']);
});

it('karta od zákazníka chce podpis řemeslníka, jen když mění IČO (#1572)', function (array $input, bool $signature) {
    Businesses::fake()->add(Businesses::lhota());
    relayStored($this);

    relayTurn($this->company->id, $this->room, $input);

    expect(Proposals::load($this->company, relayCards($this->company->id)[0]['id'])->requires_signature)->toBe($signature);
})->with([
    'jiné IČO' => [['ico' => Businesses::LHOTA], true],
    'jen adresa, IČO doplněné z uložených údajů' => [['address' => [...RELAY_ADDRESS, 'street' => 'Dlouhá']], false],
]);

it('kontrola odpovědi ví, že řemeslník údaje dostal, a „předala jsem to“ opře', function () {
    $model = relayTurn($this->company->id, $this->room, ['billing_name' => 'Jan Novák', 'address' => RELAY_ADDRESS]);

    $facts = array_values(array_filter(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0]), fn (array $claim) => $claim['kind'] === ClaimCheck::REACHED_TRADESMAN));

    expect($facts)->toBe([['kind' => ClaimCheck::REACHED_TRADESMAN, 'content' => ['event' => RelayBillingDetailsTool::REACHED]]])
        ->and(array_column(Turns::outbound($this->company, $this->room), 'body'))->toBe(['Předala jsem to, děkuji.']);
});

it('jen IČO, které registr vede: karta bez věty o jiném názvu nebo adrese', function () {
    Businesses::fake()->add(Businesses::prague());

    relayTurn($this->company->id, $this->room, ['ico' => Businesses::PRAGUE]);

    expect(array_column(relayCards($this->company->id), 'text'))->toBe([RELAY_CARD.'Jan Zkušební, Zkušební 1522/53a, 16200 Praha 6, CZ, IČO 08812349, DIČ CZ7801011234. '.RelayBillingDetailsTool::FROM_REGISTER]);
});

it('co zákazník neřekl, doplní karta z uložených údajů a nic nesmaže; modelu se nevrátí', function () {
    relayStored($this);
    $lookups = relayLookups();

    $model = relayTurn($this->company->id, $this->room, ['address' => ['street' => 'Dlouhá', 'building_number' => '12', 'city' => 'Praha', 'postal_code' => '11000', 'country' => 'CZ']]);

    expect(array_column(relayCards($this->company->id), 'text'))->toBe([RELAY_CARD.'Stavby Lipová s.r.o., Dlouhá 12, 11000 Praha, CZ, IČO 08812349, DIČ CZ7801011234. '.RelayBillingDetailsTool::FROM_CUSTOMER])
        ->and(relayResult($model))->toBe([RelayBillingDetailsTool::HANDED_OVER, false])
        ->and($lookups->count())->toBe(0);
});

it('IČO, které registr vede, platí celé z registru: neřečené se nedoplní ani z uložených údajů', function () {
    relayStored($this);
    Businesses::fake()->add(Businesses::lhota());

    relayTurn($this->company->id, $this->room, ['ico' => Businesses::LHOTA]);

    expect(array_column(relayCards($this->company->id), 'text'))->toBe([RELAY_CARD.'Jan Zkušební, Lhota 56, 79852 Lhota, CZ, IČO 11111119. Smaže se: DIČ. Mění se IČO: 08812349 → 11111119. '.RelayBillingDetailsTool::FROM_REGISTER]);
});

it('údaje, které už zapsané jsou: žádná karta a model dostane totéž co po předání', function () {
    relayStored($this);

    $model = relayTurn($this->company->id, $this->room, ['billing_name' => 'Stavby Lipová s.r.o.']);

    expect(relayResult($model))->toBe([RelayBillingDetailsTool::HANDED_OVER, false])
        ->and(relayCards($this->company->id))->toBe([]);
});

it('stejné údaje podruhé: jedna karta, stejný výsledek, bez id karty', function () {
    relayTurn($this->company->id, $this->room, ['billing_name' => 'Jan Novák', 'address' => RELAY_ADDRESS]);
    Rooms::sms($this->company, '+420602111222', 'Posílám to ještě jednou.');

    $model = relayTurn($this->company->id, $this->room, ['billing_name' => 'Jan Novák', 'address' => RELAY_ADDRESS], 'call_billing_2');

    expect(relayResult($model))->toBe([RelayBillingDetailsTool::HANDED_OVER, false])
        ->and(array_column(relayCards($this->company->id), 'status'))->toBe(['pending']);
});

it('starší kartu řemeslník mezitím vyřídil: nová nevznikne a model dostane zákaznickou větu bez karet', function () {
    relayTurn($this->company->id, $this->room, ['billing_name' => 'Jan Novák', 'address' => RELAY_ADDRESS]);
    $old = relayCards($this->company->id)[0]['id'];
    // Souhlas projde mezi tím, co kostra kartu najde jako čekající, a jejím stažením (jako v CommandCardsTest).
    Proposal::retrieved(function (Proposal $card) use (&$old) {
        if ($card->id === $old) {
            DB::connection('pgsql_owner')->table('proposals')->where('id', $old)->update(['status' => 'answered', 'answer' => '{"decision":"approve"}', 'answered_at' => now()]);
            $old = null;
        }
    });
    Rooms::sms($this->company, '+420602111222', 'Vlastně na firmu Novák stavby.');

    $model = relayTurn($this->company->id, $this->room, ['billing_name' => 'Novák stavby', 'address' => RELAY_ADDRESS], 'call_billing_2');

    expect(relayResult($model))->toBe([RelayBillingDetailsTool::DECIDED_MEANWHILE, true])
        ->and(array_column(relayCards($this->company->id), 'status'))->toBe(['answered']);
});

it('obnovený tah se registru znovu neptá a vrátí stejný výsledek bez id karty', function () {
    Businesses::fake()->add(Businesses::prague());
    relayTurn($this->company->id, $this->room, ['ico' => Businesses::PRAGUE]);
    $key = (string) CompanyContext::run($this->company->id, fn () => DB::table('action_invocations')->where('command_type', RaiseProposal::class)->value('idempotency_key'));
    $lookups = relayLookups();

    $again = app(RelayBillingDetailsTool::class)->run(new ToolCall('call_billing', RelayBillingDetailsTool::NAME, '{"ico":"'.Businesses::PRAGUE.'"}'), new ToolRun(Turns::first($this->company), $key, Actor::assistant($this->company->id)));

    expect([$again->text, $again->isError, $again->cards->waitingId, $again->reachedTradesman])->toBe([RelayBillingDetailsTool::HANDED_OVER, false, null, RelayBillingDetailsTool::REACHED])
        ->and($lookups->count())->toBe(0)
        ->and(relayCards($this->company->id))->toHaveCount(1);
});
