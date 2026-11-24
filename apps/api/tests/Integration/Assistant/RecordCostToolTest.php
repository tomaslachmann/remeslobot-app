<?php

use App\Domain\Actions\Outcome;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\RecordCost\RecordCostTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\InvocationRows;
use Tests\Support\Appointments;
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

    $this->turn = function (string $said, array $replies): FakeModel {
        $model = FakeModel::swap($replies);
        Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => $said]);
        TradesmanTurns::run($this->scene);

        return $model;
    };

    $this->call = fn (array $input = []): Reply => Reply::withToolCall(RecordCostTool::NAME, [
        'job_id' => $this->scene->jobId,
        'total' => 200000,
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

it('nejdřív se doptá, teprve další tah s údaji náklad zapíše a odpověď bez dokladu ho nezdvojí', function () {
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
    'částka je nekladná' => [0],
    'částka není v haléřích' => [20.5],
]);

it('neplatný vstup se nezapíše a výsledek vede Báru k opravě', function (array $input, string $reason) {
    $model = ($this->turn)('Přidej náklad.', [
        ($this->call)($input),
        Reply::withText('Potřebuju to upřesnit.'),
    ]);

    [$text, $error] = ReplyTurns::results($model)[0];
    expect(CompanyActions::count($this->scene->company, 'costs'))->toBe(0)
        ->and($error)->toBeTrue()
        ->and($text)->toStartWith($reason);
})->with([
    'měna nemá správný tvar' => [['currency' => 'Kč'], 'Měna musí být'],
    'datum je v budoucnu' => [['purchased_on' => '2099-12-01'], 'Datum nákupu musí být'],
    'prázdný popis' => [['description' => ' '], 'Krátce popiš náklad'],
    'zakázka není vybraná' => [['job_id' => ''], RecordCostTool::NO_JOB],
]);

it('zakázku jiné firmy neukáže ani nepřijme v tahu či v akci', function () {
    $other = Appointments::scene(phone: '602999888');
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

it('zopakuje zápis účtenky uložený před přidáním popisu', function () {
    $actor = $this->scene->tradesman();
    $input = [
        'origin' => 'receipt_photo',
        'fileId' => (string) Str::uuid7(),
        'jobId' => $this->scene->jobId,
        'supplier' => 'Hornbach',
        'purchasedOn' => '2025-11-20',
        'total' => 200000,
        'currency' => 'CZK',
        'vatAmount' => null,
        'unclear' => [],
    ];
    $result = ['cost_id' => (string) Str::uuid7(), 'unclear' => []];
    $action = new RecordCost(...[...$input, 'origin' => CostOrigin::ReceiptPhoto]);
    InvocationRows::insert($actor, $action, 'old-receipt', Outcome::Ok, [
        'input' => json_encode($input, JSON_THROW_ON_ERROR),
        'result' => json_encode($result, JSON_THROW_ON_ERROR),
    ]);

    $retry = CompanyActions::run($this->scene->company, $action, 'old-receipt', $actor);

    expect($retry->ok())->toBeTrue()
        ->and($retry->data)->toEqual($result);
});
