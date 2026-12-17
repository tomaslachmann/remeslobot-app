<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\SchemaBudget;
use App\Domain\Ai\StopReason;
use App\Domain\Assistant\Tools\RecordCost\RecordCostTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Units\Money\MoneyInput;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();
    BlindFake::knows($this->scene->jobId, 'zakázka scény z přípravy testu; v rozhovoru ji Bára má z hledání (search_records), test ten krok vynechává');

    $this->turn = function (string $said, array $replies): FakeModel {
        $model = FakeModel::swap($replies);
        Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => $said]);
        TradesmanTurns::run($this->scene);

        return $model;
    };

    $this->call = fn (array $input = []): Reply => Reply::withToolCall(RecordCostTool::NAME, [
        'job_id' => $this->scene->jobId,
        'overhead' => false,
        'total' => 2000,
        'currency' => 'CZK',
        'description' => 'cesta k Novákovi',
        'purchased_on' => null,
        ...$input,
    ]);

    $this->cost = fn (): array => (array) CompanyContext::run($this->scene->company->id, fn () => DB::table('costs')->first());
});

afterEach(fn () => Turns::repairInserts());

it('uloží náklad bez fotky a v témže tahu vrátí skutečnou částku a pokyn zeptat se na doklad', function () {
    $model = ($this->turn)('Přidej náklady za cestu k Novákovi 2000 Kč.', [
        ($this->call)(),
        Reply::withText('Přidala jsem 2 000 Kč za cestu. Máš k tomu doklad?'),
    ]);

    $cost = ($this->cost)();
    $today = CompanyContext::run($this->scene->company->id, fn () => (string) Company::current()->today());
    expect($cost)->toMatchArray([
        'origin' => 'spoken',
        'job_id' => $this->scene->jobId,
        'file_id' => null,
        'supplier' => null,
        'description' => 'cesta k Novákovi',
        'purchased_on' => $today,
        'total' => 200000,
        'currency' => 'CZK',
        'vat_amount' => null,
        'needs_clarification' => false,
    ])
        ->and(CompanyActions::count($this->scene->company, 'costs'))->toBe(1)
        ->and(ReplyTurns::results($model)[0])->toBe([
            "Náklad je zapsaný (cost_id {$cost['id']}), částka 2 000 Kč. Řekni zapsanou částku a zeptej se jen na doklad, pokud řemeslník už neřekl, že ho nemá.",
            false,
        ])
        ->and(CompanyActions::events($this->scene->company, 'cost.recorded'))->toEqual([[
            'type' => 'cost.recorded',
            'aggregate_id' => $cost['id'],
            'payload' => [
                'origin' => 'spoken',
                'job_id' => $this->scene->jobId,
                'file_id' => null,
                'total' => 200000,
                'currency' => 'czk',
                'vat_amount' => null,
                'needs_clarification' => false,
            ],
        ]]);
});

it('nejdřív se doptá, teprve další tah s údaji náklad zapíše a Bára přijme odpověď bez dokladu', function () {
    ($this->turn)('Přidej náklady za cestu k Novákovi.', [Reply::withText('Kolik cesta stála?')]);
    expect(CompanyActions::count($this->scene->company, 'costs'))->toBe(0);

    ($this->turn)('2 000 Kč, bylo to 20. listopadu 2025.', [
        ($this->call)(['purchased_on' => '2025-11-20']),
        Reply::withText('Zapsala jsem 2 000 Kč. Máš k tomu doklad?'),
    ]);
    expect(($this->cost)()['purchased_on'])->toBe('2025-11-20');

    ($this->turn)('Doklad nemám.', [Reply::withText('Dobře, zůstane bez dokladu.')]);
    expect(CompanyActions::count($this->scene->company, 'costs'))->toBe(1)
        ->and(($this->cost)()['file_id'])->toBeNull();
});

it('částka mimo strict schéma se k nástroji nedostane a náklad nevznikne', function (mixed $total) {
    expect(fn () => ($this->turn)('Přidej náklad.', [($this->call)(['total' => $total])]))
        ->toThrow(TurnFailed::class, 'Odpověď neodpovídá schématu: vstup nástroje `record_cost`: /total')
        ->and(CompanyActions::count($this->scene->company, 'costs'))->toBe(0);
})->with([
    'chybí částka' => [null],
    'částka textem' => ['2 000 Kč'],
]);

it('částku bere jako číslo, jak zní, a převede ji jednou na nejmenší jednotku měny (#2080)', function (int|float $said, string $currency, int $stored, string $spoken) {
    $model = ($this->turn)('Přidej náklad.', [($this->call)(['total' => $said, 'currency' => $currency]), Reply::withText('Zapsáno.')]);

    expect(($this->cost)())->toMatchArray(['total' => $stored, 'currency' => $currency])
        ->and(ReplyTurns::results($model)[0][0])->toContain("částka {$spoken}.");
})->with([
    'koruny' => [380, 'CZK', 38000, '380 Kč'],
    'koruny s haléři' => [1200.5, 'CZK', 120050, '1 200,50 Kč'],
    'desetinná nula' => [1200.0, 'CZK', 120000, '1 200 Kč'],
    'zápis desetinného čísla' => [0.29, 'CZK', 29, '0,29 Kč'],
    'cizí měna' => [12.99, 'EUR', 1299, '12,99 EUR'],
]);

it('neplatný vstup se nezapíše a výsledek vede Báru k opravě', function (array $input, string $reason) {
    $model = ($this->turn)('Přidej náklad.', [
        ($this->call)($input),
        Reply::withText('Potřebuju to upřesnit.'),
    ]);

    [$text, $error] = ReplyTurns::results($model)[0];
    expect(CompanyActions::count($this->scene->company, 'costs'))->toBe(0)
        ->and($error)->toBeTrue()
        ->and(mb_strtolower($text))->toContain('náklad se nezapsal')
        ->and($text)->toContain($reason);
})->with([
    'měna nemá správný tvar' => [['currency' => 'Kč'], 'Měna musí být'],
    'datum je v budoucnu' => [['purchased_on' => '2099-12-01'], 'Datum nákupu musí být'],
    'prázdný popis' => [['description' => ' '], 'Krátce popiš náklad'],
    'dlouhý popis' => [['description' => str_repeat('á', 201)], 'Krátce popiš náklad'],
    'nulová částka' => [['total' => 0], 'Částka musí být'],
    'záporná částka' => [['total' => -1], MoneyInput::INVALID],
    'částka se třemi desetinnými místy' => [['total' => 2000.555], MoneyInput::INVALID],
    'částka nad mezí' => [['total' => intdiv(RecordCost::MAX_AMOUNT, 100) + 1], MoneyInput::INVALID],
    'nejasná zakázka nebo režie' => [['job_id' => null], 'nebo jestli je to režie'],
    'zakázka i režie' => [['overhead' => true], 'nebo jestli je to režie'],
    'zakázka není vybraná' => [['job_id' => ''], RecordCostTool::NO_JOB],
]);

it('zakázku jiné firmy neukáže ani nepřijme v tahu či v akci', function () {
    $other = Appointments::scene(phone: '602999888');
    BlindFake::knows($other->jobId, 'test chyby: id, které ve firmě není nebo model nemá odkud znát; nástroj ho má odmítnout');
    $model = ($this->turn)('Přidej náklady za cestu 2 000 Kč.', [
        ($this->call)(['job_id' => $other->jobId]),
        Reply::withText('Ke které zakázce?'),
    ]);

    expect(ReplyTurns::results($model))->toBe([[RecordCostTool::NO_JOB, true]])
        ->and(fn () => CompanyActions::run($this->scene->company, new RecordCost(
            CostOrigin::Spoken, null, $other->jobId, null, null, 200000, 'CZK', null, [], 'cesta',
        ), actor: $this->scene->tradesman()))->toThrow(ModelNotFoundException::class)
        ->and(CompanyActions::count($this->scene->company, 'costs'))->toBe(0)
        ->and(CompanyActions::count($other->company, 'costs'))->toBe(0);
});

it('opakování zápisu pod stejným klíčem vrátí stejný náklad a jednu událost', function () {
    $action = new RecordCost(CostOrigin::Spoken, null, $this->scene->jobId, null, null, 200000, 'CZK', null, [], 'cesta');

    $first = CompanyActions::run($this->scene->company, $action, 'turn:record-cost:1', $this->scene->tradesman());
    $retry = CompanyActions::run($this->scene->company, $action, 'turn:record-cost:1', $this->scene->tradesman());

    expect($first->ok())->toBeTrue()
        ->and($retry->data)->toBe($first->data)
        ->and(CompanyActions::count($this->scene->company, 'costs'))->toBe(1)
        ->and(CompanyActions::events($this->scene->company, 'cost.recorded'))->toHaveCount(1);
});

it('strict schéma nákladu se vejde bez neodhadovaných omezení', function () {
    $tool = app(RecordCostTool::class)->definition();

    expect($tool->strict)->toBeTrue()
        ->and(SchemaBudget::of([$tool])->violations())->toBe([]);
});

it('jasná režie nemá zakázku a den nákupu se řídí pásmem firmy', function () {
    $now = CarbonImmutable::now('UTC')->setTime(23, 30);
    $this->travelTo($now);
    Turns::startAt($now);

    ($this->turn)('Přidej náklad 500 Kč za telefon.', [
        ($this->call)(['job_id' => null, 'overhead' => true, 'total' => 500, 'description' => 'telefon']),
        Reply::withText('Přidala jsem 500 Kč za telefon. Máš doklad?'),
    ]);

    expect(($this->cost)())->toMatchArray([
        'job_id' => null, 'total' => 50000, 'purchased_on' => $now->addDay()->toDateString(),
    ]);
});

it('dva pokyny nástroje z jedné zprávy se zapíší jednou, samostatná zpráva se zapíše zvlášť', function () {
    $call = ($this->call)();
    $duplicate = ($this->call)();
    $model = ($this->turn)('Přidej cestu za 2 000 Kč.', [
        new Reply([...$call->content, ...$duplicate->content], StopReason::ToolCall, $call->usage),
        ($this->call)(['description' => 'cestovní výdaj']),
        Reply::withText('Přidala jsem 2 000 Kč. Máš doklad?'),
    ]);

    expect(CompanyActions::count($this->scene->company, 'costs'))->toBe(1)
        ->and(CompanyActions::events($this->scene->company, 'cost.recorded'))->toHaveCount(1)
        ->and(array_column(ReplyTurns::results($model), 0)[1])->toContain('Nic nového se nezapsalo.')
        ->and(array_column(ReplyTurns::results($model), 0)[2])->toContain('Nic nového se nezapsalo.');

    ($this->turn)('Přidej další stejnou cestu za 2 000 Kč.', [($this->call)(), Reply::withText('Přidáno.')]);
    expect(CompanyActions::count($this->scene->company, 'costs'))->toBe(2);
});

it('opravitelný popis nebo datum neobsadí klíč nákladu', function () {
    ($this->turn)('Přidej cestu za 2 000 Kč.', [
        ($this->call)(['description' => ' ']),
        ($this->call)(['purchased_on' => '2099-12-01']),
        ($this->call)(),
        Reply::withText('Přidala jsem 2 000 Kč. Máš doklad?'),
    ]);

    expect(CompanyActions::count($this->scene->company, 'costs'))->toBe(1);
});

it('akce za systém nebo s údaji určenými jen pro účtenku zápis odmítne', function () {
    $company = $this->scene->company;
    $system = CompanyActions::run($company, new RecordCost(
        CostOrigin::Spoken, null, null, null, null, 200000, 'CZK', null, [], 'cesta',
    ), actor: Actor::system($company->id));
    $receiptFields = CompanyActions::run($company, new RecordCost(
        CostOrigin::Spoken, null, null, 'Hornbach', null, 200000, 'CZK', 2100, [], 'materiál',
    ), actor: $this->scene->tradesman());

    expect($system->rejectionCode('unknown'))->toBe('user_required')
        ->and($receiptFields->rejectionCode('unknown'))->toBe('invalid_spoken_cost')
        ->and(CompanyActions::count($company, 'costs'))->toBe(0);
});
