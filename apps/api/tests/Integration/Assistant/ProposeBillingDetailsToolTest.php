<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\ProposeBillingDetails\ProposeBillingDetailsTool;
use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\People\Actions\SetPersonBillingDetails;
use App\Domain\People\Actions\SetSignedPersonBillingDetails;
use App\Domain\Proposals\Commands\SetPersonBillingDetails\SetPersonBillingDetailsCommand;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardInResults;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;

/*
 * Návrh fakturačních údajů zákazníka nástrojem Báry `propose_billing_details` (#48 krok 4b) přes šev tahu s fake
 * modelem. Z volání vznikne karta s příkazem `set_person_billing_details` a nic se nezapíše, ani s povolenou oblastí;
 * po souhlasu zapíše `SetPersonBillingDetails` za řemeslníka (tady vždy s podpisem, karty zapisují IČO; kdy karta
 * podpis chce, testuje `BillingDetailsSignatureTest`). Pravidla údajů (tvar IČO a DIČ, nahrazení celých, konflikt
 * verze) testuje `PersonBillingDetailsTest`.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    $this->novak = People::create($this->scene->company, 'Jan Novák', '+420602111222');
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

const BILLING_TOOL_INPUT = [
    'name' => 'Jan Novák', 'billing_name' => 'Stavby Lipová s.r.o.',
    'address' => ['street' => 'Lipová', 'building_number' => '1522/53a', 'city' => 'Hradec Králové', 'postal_code' => '50002', 'country' => 'CZ'],
    'ico' => '088 12 349', 'dic' => 'CZ7801011234',
];

const BILLING_CARD = 'Zapsat fakturační údaje? Komu: Jan Novák, +420 602 111 222. Údaje: Stavby Lipová s.r.o., Lipová 1522/53a, 50002 Hradec Králové, CZ, IČO 08812349, DIČ CZ7801011234.';

function billingToolCall(Appointments $scene, array $input): FakeModel
{
    $model = TradesmanTurns::ask($scene, 'Novák chce fakturu na Stavby Lipová, IČO 08812349.', [Reply::withToolCall(ProposeBillingDetailsTool::NAME, $input, id: 'call_billing'), Reply::withText('Máš to na kartě.')]);
    Turns::drainEvents();

    return $model;
}

/** @return array{0: string, 1: bool} */
function billingToolResult(FakeModel $model): array
{
    [$text, $error] = ReplyTurns::results($model)[0];

    return [explode("\n\nV tomto tahu", $text)[0], $error];
}

/** @return list<array{id: string, status: string, outcome: ?string, payload: array<string, mixed>}> */
function billingCards(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [SetPersonBillingDetailsCommand::NAME])->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'status' => $card->status, 'outcome' => $card->outcome, 'payload' => json_decode($card->payload, true)])->all());
}

/** @return array<string, string> neprázdné fakturační sloupce člověka */
function billingStored(Appointments $scene, string $person): array
{
    return array_filter(People::load($scene->company, $person)['person']->only(['billing_name', 'billing_street', 'billing_building_number', 'billing_city', 'billing_postal_code', 'billing_country', 'ico', 'dic']));
}

/** @return list<object> provedené zápisy fakturačních údajů */
function billingInvocations(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => DB::table('action_invocations')->whereIn('command_type', [SetPersonBillingDetails::class, SetSignedPersonBillingDetails::class])->get()->all());
}

const BILLING_STORED = [
    'billing_name' => 'Stavby Lipová s.r.o.', 'billing_street' => 'Lipová', 'billing_building_number' => '1522/53a', 'billing_city' => 'Hradec Králové',
    'billing_postal_code' => '50002', 'billing_country' => 'CZ', 'ico' => '08812349', 'dic' => 'CZ7801011234',
];

it('vznikne karta se všemi údaji v jednom tvaru a nic se nezapíše, ani s povolenou oblastí', function (bool $granted) {
    GrantedAreas::install($granted);
    $version = People::load($this->scene->company, $this->novak)['person']->version;

    $model = billingToolCall($this->scene, BILLING_TOOL_INPUT);
    [$card] = billingCards($this->scene);

    expect(billingToolResult($model))->toBe([CardInResults::said(BILLING_CARD), false])
        ->and($card['status'])->toBe('pending')
        ->and($card['payload']['text'])->toBe(BILLING_CARD)
        ->and($card['payload']['command'])->toEqual(['type' => SetPersonBillingDetailsCommand::NAME, 'input' => [
            'person_id' => $this->novak, 'expected_version' => $version, 'name' => 'Stavby Lipová s.r.o.',
            'street' => 'Lipová', 'building_number' => '1522/53a', 'city' => 'Hradec Králové', 'postal_code' => '50002', 'country' => 'CZ',
            'ico' => '08812349', 'dic' => 'CZ7801011234',
        ]])
        ->and(billingInvocations($this->scene))->toBe([])
        ->and(billingStored($this->scene, $this->novak))->toBe([]);
})->with(['bez povolení' => [false], 's povolenou oblastí' => [true]]);

it('po podepsaném souhlasu zapíše údaje za řemeslníka', function () {
    billingToolCall($this->scene, BILLING_TOOL_INPUT);

    Proposals::approveSigned($this->scene->company, $this->scene->workerId, billingCards($this->scene)[0]['id']);
    Turns::drainEvents();
    [$invocation] = billingInvocations($this->scene);

    expect([$invocation->actor_kind, $invocation->actor_id, $invocation->outcome])->toBe(['tradesman', $this->scene->workerId, 'ok'])
        ->and(billingStored($this->scene, $this->novak))->toBe(BILLING_STORED)
        ->and(billingCards($this->scene)[0]['outcome'])->toBe('approved');
});

it('karta, kterou předběhl novější zápis, po souhlasu nic nepřepíše', function () {
    billingToolCall($this->scene, BILLING_TOOL_INPUT);
    $version = People::load($this->scene->company, $this->novak)['person']->version;
    CompanyActions::run($this->scene->company, SetPersonBillingDetails::withoutSignature($this->novak, null, null, null, 'CZ12345678', $version));

    Proposals::approveSigned($this->scene->company, $this->scene->workerId, billingCards($this->scene)[0]['id']);
    Turns::drainEvents();

    expect(billingStored($this->scene, $this->novak))->toBe(['dic' => 'CZ12345678'])
        ->and(billingCards($this->scene)[0]['outcome'])->not->toBe('approved');
});

it('karta řekne, co se smaže, a bez údajů nabídne smazat všechny', function (array $input, string $text) {
    $version = People::load($this->scene->company, $this->novak)['person']->version;
    CompanyActions::run($this->scene->company, SetPersonBillingDetails::withoutSignature($this->novak, 'Novák Interiéry', new BusinessAddress('Lipová', null, 'Brno', null, null), '08812349', null, $version));

    billingToolCall($this->scene, $input);

    expect(billingCards($this->scene)[0]['payload']['text'])->toBe($text);
})->with([
    'nový název a IČO, adresa zmizí' => [['name' => 'Jan Novák', 'billing_name' => 'Stavby Lipová s.r.o.', 'ico' => '08812349'], 'Zapsat fakturační údaje? Komu: Jan Novák, +420 602 111 222. Údaje: Stavby Lipová s.r.o., IČO 08812349. Smaže se: adresa.'],
    'nic' => [['name' => 'Jan Novák'], 'Smazat fakturační údaje? Komu: Jan Novák, +420 602 111 222.'],
]);

it('neplatné údaje nebo nejistý člověk kartu nezaloží a model ví proč', function (array $input, string $result) {
    $model = billingToolCall($this->scene, [...BILLING_TOOL_INPUT, ...$input]);

    expect(billingToolResult($model)[0])->toContain($result)
        ->and(billingCards($this->scene))->toBe([])
        ->and(billingStored($this->scene, $this->novak))->toBe([]);
})->with([
    'IČO se špatnou kontrolní číslicí' => [['ico' => '08812348'], 'Nic se nenavrhlo: '],
    'DIČ bez CZ' => [['dic' => '7801011234'], 'Nic se nenavrhlo: '],
    'nikdo takový' => [['name' => 'Eva Malá'], 'Nikoho takového mezi lidmi firmy nemáš.'],
    'jen příjmení: kandidát, ne jistota' => [['name' => 'Novák'], 'Pošli propose_billing_details znovu s person_id'],
]);

it('člověk jiné firmy podle person_id neexistuje a karta nevznikne', function () {
    $other = Companies::create('Cizí firma');
    $foreign = People::create($other, 'Jana Horáková', '+420777555444');
    BlindFake::knows($foreign, 'test chyby: id, které ve firmě není nebo model nemá odkud znát; nástroj ho má odmítnout');

    $model = billingToolCall($this->scene, [...BILLING_TOOL_INPUT, 'name' => 'Jana Horáková', 'person_id' => $foreign]);

    expect(billingToolResult($model)[0])->toContain('Nikoho takového')
        ->and(billingCards($this->scene))->toBe([])
        ->and(billingStored($this->scene, $this->novak))->toBe([])
        ->and(array_filter(People::load($other, $foreign)['person']->only(['billing_name', 'ico'])))->toBe([]);
});

it('návrh, který nic nemění, kartu nezaloží a model ví proč', function (bool $stored, array $input) {
    if ($stored) {
        $version = People::load($this->scene->company, $this->novak)['person']->version;
        CompanyActions::run($this->scene->company, SetPersonBillingDetails::withoutSignature($this->novak, 'Stavby Lipová s.r.o.', new BusinessAddress('Lipová', '1522/53a', 'Hradec Králové', '50002', 'CZ'), '08812349', 'CZ7801011234', $version));
    }

    $model = billingToolCall($this->scene, $input);

    expect(billingToolResult($model))->toBe(['Nic se nenavrhlo: Fakturační údaje už jsou zapsané přesně takhle, není co měnit.', true])
        ->and(billingCards($this->scene))->toBe([]);
})->with([
    'stejné údaje, jaké už má' => [true, BILLING_TOOL_INPUT],
    'smazání u člověka bez údajů' => [false, ['name' => 'Jan Novák']],
]);

it('stejný návrh ve druhém tahu druhou kartu nezaloží, jiný starou kartu nahradí', function (array $again, array $statuses, string $cardText, string $said) {
    billingToolCall($this->scene, BILLING_TOOL_INPUT);

    $model = billingToolCall($this->scene, $again);
    $cards = billingCards($this->scene);

    expect(billingToolResult($model))->toBe([CardInResults::said($cardText, $said), false])
        ->and(array_column($cards, 'status'))->toBe($statuses)
        ->and(end($cards)['payload']['text'])->toBe($cardText);
})->with([
    'stejné údaje: čeká jen první karta' => [BILLING_TOOL_INPUT, ['pending'], BILLING_CARD, ProposeDecision::PENDING],
    'opravené DIČ: první stažená, čeká nová' => [[...BILLING_TOOL_INPUT, 'dic' => 'CZ08812349'], ['withdrawn', 'pending'],
        'Zapsat fakturační údaje? Komu: Jan Novák, +420 602 111 222. Údaje: Stavby Lipová s.r.o., Lipová 1522/53a, 50002 Hradec Králové, CZ, IČO 08812349, DIČ CZ08812349.',
        ProposeDecision::PENDING.' '.CommandCards::REPLACED],
]);

it('návrh pro jiného člověka jeho čekající kartu nestáhne', function () {
    People::create($this->scene->company, 'Karel Svoboda', '+420603333444');
    billingToolCall($this->scene, BILLING_TOOL_INPUT);

    billingToolCall($this->scene, [...BILLING_TOOL_INPUT, 'name' => 'Karel Svoboda']);

    expect(array_column(billingCards($this->scene), 'status'))->toBe(['pending', 'pending']);
});

it('po opravě se schválí jen nová karta a zapíše opravené údaje', function () {
    billingToolCall($this->scene, BILLING_TOOL_INPUT);
    billingToolCall($this->scene, [...BILLING_TOOL_INPUT, 'dic' => 'CZ08812349']);

    Proposals::approveSigned($this->scene->company, $this->scene->workerId, billingCards($this->scene)[1]['id']);
    Turns::drainEvents();

    expect(billingStored($this->scene, $this->novak))->toBe([...BILLING_STORED, 'dic' => 'CZ08812349'])
        ->and(array_column(billingCards($this->scene), 'outcome'))->toBe(['withdrawn', 'approved']);
});
