<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\SchemaBudget;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Tools\CancelCost\CancelCostTool;
use App\Domain\Assistant\Tools\ClarifyCost\ClarifyCostTool;
use App\Domain\Assistant\Tools\ReadReceipt\ReceiptOutcomeText;
use App\Domain\Assistant\Tools\RecordCost\RecordCostTool;
use App\Domain\Costs\Actions\AttachCostReceipt;
use App\Domain\Costs\Actions\CancelCost;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\Actions\RestoreCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReceiptTurns;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;

/*
 * Zrušení chybně zapsaného nákladu a jeho vrácení (#1544, story #65 UC-5): `cancel_cost(cost_id, restore)`. Zrušení je
 * stav, ne smazání: řádek i doklad zůstanou, náklad vypadne z výpisu, hledání, čtení, součtu i z kandidátů doložení.
 * Odvozený fake bere `cost_id` z bloku paměti nástrojů ({@see ToolMemories::remembered()}); náklady z přípravy testu
 * zná přes `ReceiptTurns::spoken()`. Každý uživatel firmy je zatím vlastník, role se tu nerozlišují.
 * „Teď“ je pondělí 23. 11. 2026 10:00 v pásmu firmy.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „Ten náklad za parkování smaž, byl to omyl“ | zrušen, věta s tím, co se zrušilo, ze součtů zmizí |
 * | „Vrať ho“ | obnoven |
 * | nejasné, který náklad | otázka, nic se nemění |
 * | náklad na vystavené faktuře | dnes nastat nemůže (vazba nákladu na doklad přijde v #1464) |
 * | už zrušený | beze změny |
 * | doklad u zrušeného nákladu z věty (zapsaný dvakrát) | doklad jde odpojit a doložit k platnému; nic jiného se nad zrušeným nemění |
 * | odpojení od zrušeného s cost_id platné duplicity | doklad se odpojí, platný náklad se nemění |
 * | vrácení, Bára už cost_id nemá | řekne, že vrátit neumí, a nabídne nový zápis (trvalé vrácení s #1546/#1549) |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TimeTravel::to($this, '2026-11-23 10:00');
    $this->turns = ReceiptTurns::install();
    $this->scene = $this->turns->scene;
    $this->owner = Actor::assistantFor($this->scene->company->id, $this->scene->workerId);

    $this->cancel = fn (string $id, bool $restore = false): Reply => Reply::withToolCall(CancelCostTool::NAME, ['cost_id' => $id, 'restore' => $restore]);
    $this->direct = fn (string $id, bool $restore = false, ?Closure $run = null) => RecordTools::call(
        $run === null ? RecordTools::run($this->scene, AssistantMode::Tradesman, $this->owner) : $run(), CancelCostTool::NAME, ['cost_id' => $id, 'restore' => $restore],
    );
    $this->cancelledAt = fn (string $id): mixed => CompanyContext::run($this->scene->company->id, fn () => DB::table('costs')->where('id', $id)->value('cancelled_at'));
    $this->events = fn (string $name): array => CompanyActions::events($this->scene->company, "cost.{$name}");

    $this->in = fn (Closure $read) => CompanyContext::run($this->scene->company->id, fn () => $read(app(RecordKinds::class)));
    $this->listed = fn (): array => ($this->in)(fn (RecordKinds $kinds) => array_map(fn (RecordRow $row) => $row->address->id, $kinds->list($kinds->query('costs'), $this->owner)->items));
    $this->found = fn (string $text): array => ($this->in)(fn (RecordKinds $kinds) => array_map(fn (RecordRow $row) => $row->address->id, $kinds->search(new TextQuery($text), $kinds->query('costs'), $this->owner)->items));
    $this->spent = fn (): int => ($this->in)(fn (RecordKinds $kinds) => $kinds->total('costs', 'spent', [], $this->owner)->value);
});

afterEach(fn () => Turns::repairInserts());

it('„smaž ho, byl to omyl“ s cost_id z paměti zruší náklad a řekne co; „vrať ho“ ho obnoví', function () {
    ToolMemories::say($this->scene, 'Zapiš parkování u Dvořáků 380 Kč.', Reply::withToolCall(RecordCostTool::NAME, [
        'job_id' => $this->scene->jobId, 'overhead' => false, 'total' => 380, 'currency' => 'CZK', 'description' => 'parkování u Dvořáků', 'purchased_on' => null,
    ]));
    TimeTravel::to($this, '2026-11-23 10:03');

    $cancelled = ToolMemories::say($this->scene, 'To parkování smaž, byl to omyl.', function (Prompt $prompt): Reply {
        preg_match('~cost_id ([0-9a-f-]{36})~', ToolMemories::remembered($prompt, RecordCostTool::NAME)['result'], $cost);

        return ($this->cancel)($cost[1] ?? 'nevim');
    });
    $id = $this->turns->costIds()[0];

    expect(ReplyTurns::results($cancelled)[0][1])->toBeFalse()
        ->and(ReplyTurns::results($cancelled)[0][0])->toStartWith('Náklad je zrušený')
        ->toContain('"description":"parkování u Dvořáků"', '"purchased_on":"2026-11-23"', '"total":"380 Kč"', 'Dřívější výpisy a součty nákladů ho ještě obsahují a už neplatí')
        ->and(($this->cancelledAt)($id))->not->toBeNull()
        ->and(CompanyActions::count($this->scene->company, 'costs'))->toBe(1)
        ->and(($this->events)('cancelled'))->toEqual([[
            'type' => 'cost.cancelled', 'aggregate_id' => $id,
            'payload' => ['origin' => 'spoken', 'job_id' => $this->scene->jobId, 'file_id' => null, 'total' => 38000, 'currency' => 'czk'],
        ]])
        ->and(($this->spent)())->toBe(0);
    TimeTravel::to($this, '2026-11-23 10:05');

    $restored = ToolMemories::say($this->scene, 'Vrať ho, spletl jsem se.', fn (Prompt $prompt): Reply => ($this->cancel)(
        (string) (ToolMemories::remembered($prompt, CancelCostTool::NAME)['input']['cost_id'] ?? 'nevim'), restore: true,
    ));

    expect(ReplyTurns::results($restored)[0][0])->toStartWith('Náklad je obnovený')->toContain('"total":"380 Kč"')
        ->and(($this->cancelledAt)($id))->toBeNull()
        ->and(($this->events)('restored'))->toHaveCount(1)
        ->and(($this->events)('restored')[0]['payload'])->toBe(($this->events)('cancelled')[0]['payload'])
        ->and(($this->spent)())->toBe(38000);
});

it('nejasné, který náklad: Bára se zeptá a nic se nezmění', function () {
    $this->turns->spoken(38000, 'parkování u Dvořáků');
    $this->turns->spoken(52000, 'parkování u Malých');

    $model = ToolMemories::say($this->scene, 'To parkování smaž.', Reply::withText('Které parkování myslíš, u Dvořáků, nebo u Malých?'));

    expect(ReplyTurns::results($model))->toBe([])
        ->and(($this->events)('cancelled'))->toBe([])
        ->and(($this->spent)())->toBe(90000);
});

it('zrušený náklad zmizí z výpisu, hledání, čtení i součtu; po obnovení je zpátky', function () {
    $trip = $this->turns->spoken(124000, 'cesta do Kolína');
    $glue = $this->turns->spoken(30000, 'lepidlo');
    $read = fn (string $id): ?array => ($this->in)(fn (RecordKinds $kinds) => $kinds->read("costs/{$id}", $this->owner));

    ($this->direct)($trip);

    expect(($this->listed)())->toBe([$glue])
        ->and(($this->found)('Kolín'))->toBe([])
        ->and($read($trip))->toBeNull()
        ->and(($this->spent)())->toBe(30000);

    ($this->direct)($trip, restore: true);

    expect(($this->listed)())->toEqualCanonicalizing([$trip, $glue])
        ->and(($this->found)('Kolín'))->toBe([$trip])
        ->and($read($trip))->toMatchArray(['cost_id' => $trip, 'total' => '1 240 Kč'])
        ->and(($this->spent)())->toBe(154000);
});

it('už zrušený náklad i obnovení nezrušeného: beze změny a bez další události', function () {
    $cost = $this->turns->spoken(38000, 'parkování');

    $first = ($this->direct)($cost);
    $again = ($this->direct)($cost);
    $restoreActive = ($this->direct)($this->turns->spoken(5000, 'káva'), restore: true);

    expect($first->isError)->toBeFalse()
        ->and($again->text)->toStartWith('Tenhle náklad už je zrušený, nic se nezměnilo.')->toContain('"total":"380 Kč"')
        ->and($restoreActive->text)->toStartWith('Tenhle náklad zrušený není a počítá se, nic se nezměnilo.')
        ->and(($this->events)('cancelled'))->toHaveCount(1)
        ->and(($this->events)('restored'))->toBe([]);
});

it('obnovený tah téže zprávy zrušení nezdvojí a výsledek řekne stav, který platí teď', function () {
    $cost = $this->turns->spoken(38000, 'parkování');
    $message = RecordTools::run($this->scene, AssistantMode::Tradesman, $this->owner);

    ($this->direct)($cost, run: fn () => $message);
    $retry = ($this->direct)($cost, run: fn () => $message);
    expect($retry->text)->toStartWith('Náklad je zrušený')
        ->and(($this->events)('cancelled'))->toHaveCount(1);

    // Mezitím ho další zpráva obnovila; přehraný příkaz zrušení stav nevrátí a výsledek neřekne, že je zrušený.
    ($this->direct)($cost, restore: true);
    $late = ($this->direct)($cost, run: fn () => $message);

    expect($late->text)->toStartWith('Tenhle náklad zrušený není a počítá se')
        ->and(($this->cancelledAt)($cost))->toBeNull()
        ->and(($this->events)('cancelled'))->toHaveCount(1);
});

it('hranice firmy: cizí, neexistující nebo nesmyslné cost_id nic nezmění', function (string $which) {
    $other = Appointments::scene(Companies::create('Novák instalace'), '777999888');
    $foreign = CompanyActions::string(CompanyActions::run($other->company, new RecordCost(
        CostOrigin::Spoken, null, null, null, null, 99900, 'CZK', null, [], 'cizí náklad',
    ), actor: $other->tradesman())->data['cost_id'] ?? null, 'Cizí náklad se nezapsal.');
    Turns::drainEvents();
    $id = ['cizí' => $foreign, 'neexistující' => '0198f7a2-0000-7000-8000-000000000000', 'nesmysl' => 'parkování'][$which];
    BlindFake::knows($id, 'id podstrčené testem: hlídá, že nástroj cizí ani vymyšlené cost_id nezmění');

    $model = ToolMemories::say($this->scene, 'To parkování smaž.', ($this->cancel)($id));

    expect(ReplyTurns::results($model)[0])->toBe([CancelCostTool::NOT_FOUND, true])
        ->and(CompanyContext::run($other->company->id, fn () => DB::table('costs')->whereNotNull('cancelled_at')->count()))->toBe(0)
        ->and(CompanyActions::events($other->company, 'cost.cancelled'))->toBe([]);
})->with(['cizí', 'neexistující', 'nesmysl']);

it('doklad: fotka u zrušené účtenky zůstane, read_receipt řekne, že je náklad zrušený, a fotku znovu nečte', function () {
    $file = $this->turns->png('zrusena-uctenka');
    $this->turns->read($file, $this->turns->receipt());
    [$cost] = $this->turns->costIds();
    BlindFake::knows($cost, 'účtenka zapsaná v přípravě testu; v rozhovoru ji Bára má z výsledku read_receipt');
    ($this->direct)($cost);

    $again = $this->turns->read($file, said: 'Co je s tou účtenkou?');

    expect(ReceiptTurns::result($again))->toStartWith(sprintf(trim(explode('%s', ReceiptOutcomeText::COST_CANCELLED)[0]), $cost))
        ->toContain('"supplier":"Hornbach Brno"', CancelCostTool::NAME)
        ->and(ReceiptTurns::paid($again))->toBeFalse()
        ->and($this->turns->costs())->toBe([['file_id' => $file, 'job_id' => null, 'total' => 123450, 'origin' => 'receipt_photo']])
        ->and(CompanyActions::count($this->scene->company, 'files'))->toBe(1);
});

it('zrušený náklad z věty: clarify_cost ho nenajde, doložit k němu fotku nejde a mezi kandidáty není', function () {
    $cost = $this->turns->spoken(123450, 'materiál z Hornbachu');
    ($this->direct)($cost);

    $clarify = RecordTools::call(RecordTools::run($this->scene, AssistantMode::Tradesman, $this->owner), ClarifyCostTool::NAME, [
        'cost_id' => $cost, 'supplier' => 'Hornbach', 'purchased_on' => null, 'total' => null, 'currency' => null, 'job_id' => null, 'overhead' => false,
    ]);
    $file = $this->turns->png('ke-zrusenemu');

    expect($clarify->isError)->toBeTrue()
        ->and($clarify->text)->toStartWith('Tenhle náklad tu není.')
        ->and(fn () => CompanyActions::run($this->scene->company, new AttachCostReceipt($cost, $file, 123450, 'CZK'), actor: $this->scene->tradesman()))
        ->toThrow(ModelNotFoundException::class);

    // Fotka se stejnou částkou: zrušený náklad z věty mezi kandidáty není, účtenka se zapíše sama.
    $this->turns->read($file, $this->turns->receipt(['job' => 'job', 'job_id' => $this->scene->jobId]));

    expect($this->turns->costs())->toBe([
        ['file_id' => null, 'job_id' => $this->scene->jobId, 'total' => 123450, 'origin' => 'spoken'],
        ['file_id' => $file, 'job_id' => $this->scene->jobId, 'total' => 123450, 'origin' => 'receipt_photo'],
    ])->and(($this->events)('receipt_attached'))->toBe([]);
});

it('doklad u zrušeného duplicitního nákladu jde odpojit a doložit k platnému; nic jiného zrušený náklad nepustí', function () {
    $cancelled = $this->turns->spoken(123450, 'materiál z Hornbachu');
    $valid = $this->turns->spoken(123450, 'materiál z Hornbachu');
    $file = $this->turns->png('duplicita');
    CompanyActions::run($this->scene->company, new AttachCostReceipt($cancelled, $file, 123450, 'CZK'), actor: $this->scene->tradesman());
    ($this->direct)($cancelled);

    $amount = $this->turns->read($file, input: ['mode' => 'use_receipt_amount'], said: 'Vezmi to podle účtenky.');
    $detached = $this->turns->read($file, input: ['mode' => 'detach'], said: 'Ta účtenka patří k tomu druhému.');

    expect(ReceiptTurns::result($amount))->toStartWith(sprintf(trim(explode('%s', ReceiptOutcomeText::COST_CANCELLED)[0]), $cancelled))->toContain('mode detach')
        ->and(ReceiptTurns::result($detached))->toStartWith('Fotka je odpojená od nákladu (cost_id '.$cancelled.')')
        ->toContain('je zrušený a v součtech není')
        ->and(($this->cancelledAt)($cancelled))->not->toBeNull()
        ->and($this->turns->events('detached'))->toHaveCount(1);

    $attached = $this->turns->read($file, $this->turns->receipt(['job' => 'job', 'job_id' => $this->scene->jobId]), ['cost_id' => $valid, 'mode' => 'attach'], 'Dolož ji k tomu platnému.');
    $clarify = RecordTools::call(RecordTools::run($this->scene, AssistantMode::Tradesman, $this->owner), ClarifyCostTool::NAME, [
        'cost_id' => $cancelled, 'supplier' => 'Hornbach', 'purchased_on' => null, 'total' => null, 'currency' => null, 'job_id' => null, 'overhead' => false,
    ]);
    ($this->direct)($cancelled, restore: true);

    expect(ReceiptTurns::result($attached))->toStartWith('Fotka je teď doklad u nákladu z věty (cost_id '.$valid.')')
        ->and($clarify->isError)->toBeTrue()
        ->and($this->turns->costs())->toBe([
            ['file_id' => null, 'job_id' => $this->scene->jobId, 'total' => 123450, 'origin' => 'spoken'],
            ['file_id' => $file, 'job_id' => $this->scene->jobId, 'total' => 123450, 'origin' => 'spoken'],
        ])
        ->and(($this->cancelledAt)($cancelled))->toBeNull()
        ->and(($this->spent)())->toBe(246900);
});

it('odpojení od zrušeného nákladu s cost_id platné duplicity doklad odpojí a platný náklad nechá být', function () {
    $cancelled = $this->turns->spoken(123450, 'materiál z Hornbachu');
    $valid = $this->turns->spoken(123450, 'materiál z Hornbachu');
    $file = $this->turns->png('duplicita-s-cost-id');
    CompanyActions::run($this->scene->company, new AttachCostReceipt($cancelled, $file, 123450, 'CZK'), actor: $this->scene->tradesman());
    ($this->direct)($cancelled);

    $detached = $this->turns->read($file, input: ['cost_id' => $valid, 'mode' => 'detach'], said: 'Ta účtenka patří k tomu druhému.');

    expect(ReceiptTurns::result($detached))->toStartWith('Fotka je odpojená od nákladu (cost_id '.$cancelled.')')
        ->and($this->turns->costs())->toBe([
            ['file_id' => null, 'job_id' => $this->scene->jobId, 'total' => 123450, 'origin' => 'spoken'],
            ['file_id' => null, 'job_id' => $this->scene->jobId, 'total' => 123450, 'origin' => 'spoken'],
        ])
        ->and(($this->cancelledAt)($cancelled))->not->toBeNull()
        ->and(($this->cancelledAt)($valid))->toBeNull()
        ->and($this->turns->events('attached'))->toHaveCount(1);
});

it('vrácení s cost_id, které nesedí: pravdivá věta bez slepé cesty do výpisu, odkaz na deník a žádný nový zápis (#1549)', function () {
    $active = $this->turns->spoken(38000, 'parkování');
    $unknown = '0198f7a2-0000-7000-8000-000000000000';

    $missing = ($this->direct)($unknown, restore: true);
    $nonsense = ($this->direct)('benzín', restore: true);
    $cancel = ($this->direct)($unknown);

    expect([$missing->text, $missing->isError])->toBe([CancelCostTool::RESTORE_NOT_FOUND, true])
        ->and($missing->text)->toContain('v deníku tvých kroků')->toContain('znovu nezapisuj')->not->toContain('record_cost')->not->toContain('list_records nebo search_records nad druhem costs')
        ->and($nonsense->text)->toBe(CancelCostTool::RESTORE_NOT_FOUND)
        ->and($cancel->text)->toBe(CancelCostTool::NOT_FOUND)
        ->and(($this->cancelledAt)($active))->toBeNull();
});

it('popis nástrojů říká modelu před rozhodnutím, že zrušený náklad se nezapisuje znovu a kde se vrací (#1549)', function () {
    $cancel = app(CancelCostTool::class)->definition()->description;
    $record = app(RecordCostTool::class)->definition()->description;

    expect($cancel)->toContain('v deníku tvých kroků')->toContain('Vrátit')->toContain('znovu nezapisuj')
        ->and($record)->toContain('Dřív zrušený náklad nezapisuj znovu')->toContain('Vrátit');
});

it('zrušení a obnovení mají stejnou třídu rizika (jeden nástroj s jedním riskType) a schéma se vejde do rozpočtu', function () {
    $tool = app(CancelCostTool::class);

    expect(class_implements(RestoreCost::class))->toEqualCanonicalizing(class_implements(CancelCost::class))
        ->and($tool->riskType())->toBe(CancelCost::class)
        ->and($tool->definition()->strict)->toBeTrue()
        ->and(SchemaBudget::of([$tool->definition()])->violations())->toBe([]);
});
