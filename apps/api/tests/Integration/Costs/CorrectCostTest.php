<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Costs\Actions\AttachCostReceipt;
use App\Domain\Costs\Actions\CancelCost;
use App\Domain\Costs\Actions\ClarifyCost;
use App\Domain\Costs\Actions\CorrectCost;
use App\Domain\Costs\Actions\CorrectCostFromReceipt;
use App\Domain\Costs\Actions\DetachCostReceipt;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\Actions\RestoreCost;
use App\Domain\Costs\Cost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Costs\CostTotals;
use App\Domain\Costs\Receipts\Attachment\ReceiptAttachmentFlow;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReceiptTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Oprava už jistých údajů zapsaného nákladu (#1545 částka, popis a datum, #1462 zakázka) přes šev 1: `CorrectCost`.
 * Akce nad nákladem z věty i nad účtenkou z fotky (u té jen zakázka), s verzí, kterou Bára viděla. „Teď“ je pondělí
 * 23. 11. 2026 10:00 v pásmu firmy.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „Ta cesta byla za 2 500, ne 2 000“ | částka téhož nákladu 2 500, událost se starou i novou, součty zakázky se přepočítají |
 * | popis a datum | změněné, událost nese jen kódy `description` a `purchased_on` |
 * | jiná zakázka / režie / z režie na zakázku | náklad přejde, součet staré zakázky klesne a nové vzroste |
 * | stejná hodnota | beze změny a bez události |
 * | účtenka z fotky | zakázka jde, částka, datum a popis ne |
 * | zrušený, změněný mezitím, cizí zakázka či firma | odmítnuto / 404, nic se nemění |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TimeTravel::to($this, '2026-11-23 10:00');
    $this->turns = ReceiptTurns::install();
    $this->scene = $this->turns->scene;
    $this->run = fn (Action $action): Result => CompanyActions::run($this->scene->company, $action, actor: $this->scene->tradesman());
    $this->row = fn (string $cost): array => (array) CompanyContext::run($this->scene->company->id, fn () => DB::table('costs')->where('id', $cost)->first(['total', 'description', 'purchased_on', 'job_id', 'file_id', 'version']));
    $this->correct = fn (string $cost, ?int $total = null, ...$rest): Result => ($this->run)(new CorrectCost($cost, ($this->row)($cost)['version'], $total, ...$rest));
    // Součet nákladů zakázky `$job` (null = režie) po měnách, jako ho čtou šuplík i „zbývá na práci“.
    $this->spent = fn (?string $job): int => CompanyContext::run($this->scene->company->id, fn () => CostTotals::of(
        Cost::query()->whereNull('cancelled_at')->where(fn ($query) => $job === null ? $query->whereNull('job_id') : $query->where('job_id', $job)),
    )->sum('CZK'));
    $this->otherJob = Jobs::create($this->scene->company, People::create($this->scene->company, 'Nová zákaznice', '+420602555998'), 'Jiná zakázka');
    $this->events = fn (): array => array_column(CompanyActions::events($this->scene->company, 'cost.corrected'), 'payload');
});

afterEach(fn () => Turns::repairInserts());

it('„doklad nemám“ se zapíše i zruší a událost ho nese v payloadu verze 2 (#1550)', function () {
    $cost = $this->turns->spoken(200000);

    expect(($this->correct)($cost, noReceipt: true)->ok())->toBeTrue()
        ->and(($this->correct)($cost, noReceipt: true)->data['unchanged'] ?? null)->toBeTrue()
        ->and(($this->correct)($cost, noReceipt: false)->ok())->toBeTrue()
        ->and(array_map(fn (array $payload) => [$payload['fields'], $payload['no_receipt']], ($this->events)()))->toBe([[['no_receipt'], true], [['no_receipt'], false]])
        ->and(CompanyContext::run($this->scene->company->id, fn () => DB::table('domain_events')->where('type', 'cost.corrected')->distinct()->pluck('schema_version')->all()))->toBe([2]);
});

it('opraví částku a přepočítá součet zakázky; událost nese starou i novou částku', function () {
    $cost = $this->turns->spoken(200000, 'cesta k Novákovi');
    $this->turns->spoken(30000, 'materiál');
    $job = $this->scene->jobId;
    expect(($this->spent)($job))->toBe(230000);

    $result = ($this->correct)($cost, 250000);

    expect($result->ok())->toBeTrue()
        ->and($result->data)->toEqual(['cost_id' => $cost, 'unchanged' => false, 'fields' => ['total'], 'version' => 2])
        ->and(($this->row)($cost))->toMatchArray(['total' => 250000, 'description' => 'cesta k Novákovi', 'version' => 2])
        ->and(($this->spent)($job))->toBe(280000)
        ->and(($this->events)())->toEqual([[
            'fields' => ['total'], 'previous_total' => 200000, 'total' => 250000, 'currency' => 'czk', 'previous_job_id' => $job, 'job_id' => $job, 'cost_only' => false, 'no_receipt' => false,
        ]]);
});

it('opraví popis a datum bez textu v události', function () {
    $cost = $this->turns->spoken(200000, 'cesta');

    $result = ($this->correct)($cost, description: '  cesta k Malému  ', purchasedOn: '2026-11-20');

    expect($result->ok())->toBeTrue()
        ->and($result->data['fields'])->toBe(['description', 'purchased_on'])
        ->and(($this->row)($cost))->toMatchArray(['total' => 200000, 'description' => 'cesta k Malému', 'purchased_on' => '2026-11-20'])
        ->and(json_encode(($this->events)()))->not->toContain('Malému')->not->toContain('2026-11-20')
        ->and(($this->events)()[0]['fields'])->toBe(['description', 'purchased_on']);
});

it('přesune náklad na jinou zakázku, do režie i zpět a součty obou stran sedí', function () {
    $cost = $this->turns->spoken(200000, 'cesta');
    $job = $this->scene->jobId;
    $other = $this->otherJob;

    expect(($this->correct)($cost, jobId: $other)->ok())->toBeTrue()
        ->and(($this->spent)($job))->toBe(0)
        ->and(($this->spent)($other))->toBe(200000);

    expect(($this->correct)($cost, overhead: true)->ok())->toBeTrue()
        ->and(($this->row)($cost)['job_id'])->toBeNull()
        ->and(($this->spent)($other))->toBe(0)
        ->and(($this->spent)(null))->toBe(200000);

    expect(($this->correct)($cost, jobId: $job)->ok())->toBeTrue()
        ->and(($this->spent)(null))->toBe(0)
        ->and(($this->spent)($job))->toBe(200000)
        ->and(array_column(($this->events)(), 'previous_job_id'))->toBe([$job, $other, null])
        ->and(array_column(($this->events)(), 'job_id'))->toBe([$other, null, $job]);
});

it('stejná hodnota není změna: bez události, bez nové verze', function () {
    $cost = $this->turns->spoken(200000, 'cesta');

    $result = ($this->correct)($cost, 200000, description: 'cesta', jobId: strtoupper($this->scene->jobId));

    expect($result->ok())->toBeTrue()
        ->and($result->data)->toEqual(['cost_id' => $cost, 'unchanged' => true, 'version' => 1])
        ->and(($this->row)($cost)['version'])->toBe(1)
        ->and(($this->events)())->toBe([]);
});

it('u účtenky z fotky přeřadí zakázku, přečtené údaje nechá', function () {
    $file = $this->turns->photo(FileFixtures::png('uctenka'));
    $created = ($this->run)(new RecordCost(CostOrigin::ReceiptPhoto, $file, $this->scene->jobId, 'Hornbach', '2026-11-20', 90000, 'CZK', null, []));
    $cost = $created->data['cost_id'];

    $refused = array_map(fn (array $input): ?string => ($this->correct)($cost, ...$input)->data['code'] ?? null, [
        'částka' => ['total' => 100000], 'popis' => ['description' => 'jiný'], 'datum' => ['purchasedOn' => '2026-11-21'],
    ]);
    $moved = ($this->correct)($cost, jobId: $this->otherJob);

    expect($refused)->toBe(['částka' => 'read_from_receipt', 'popis' => 'read_from_receipt', 'datum' => 'read_from_receipt'])
        ->and($moved->ok())->toBeTrue()
        ->and(($this->row)($cost))->toMatchArray(['total' => 90000, 'purchased_on' => '2026-11-20', 'job_id' => $this->otherJob])
        ->and(($this->spent)($this->otherJob))->toBe(90000);
});

it('odmítne zrušený náklad, dokud se neobnoví', function () {
    $cost = $this->turns->spoken(200000, 'cesta');
    expect(($this->run)(new CancelCost($cost))->ok())->toBeTrue();

    $refused = ($this->correct)($cost, 250000);
    expect($refused->data['code'] ?? null)->toBe('cost_cancelled')
        ->and(($this->row)($cost)['total'])->toBe(200000);

    expect(($this->run)(new RestoreCost($cost))->ok())->toBeTrue()
        ->and(($this->correct)($cost, 250000)->ok())->toBeTrue()
        ->and(($this->row)($cost)['total'])->toBe(250000);
});

it('zastaralá verze nad mezitím zrušeným nákladem je konflikt, ne zrušený náklad', function () {
    $cost = $this->turns->spoken(200000, 'cesta');
    $seen = ($this->row)($cost)['version'];
    expect(($this->run)(new CancelCost($cost))->ok())->toBeTrue();

    expect(($this->run)(new CorrectCost($cost, $seen, 250000))->outcome)->toBe(Outcome::Conflict)
        ->and(($this->correct)($cost, 250000)->data['code'] ?? null)->toBe('cost_cancelled');
});

it('nejasný údaj se opravou neposílá, doplňuje ho upřesnění; oprava jistého údaje nejasný nechá', function () {
    $file = $this->turns->photo(FileFixtures::png('nejasna-zakazka'));
    $created = ($this->run)(new RecordCost(CostOrigin::ReceiptPhoto, $file, null, 'Hornbach', '2026-11-20', 90000, 'CZK', null, ['job']));
    $cost = $created->data['cost_id'];
    $before = ($this->row)($cost);

    $moved = ($this->correct)($cost, jobId: $this->otherJob);
    $overhead = ($this->correct)($cost, overhead: true);

    expect([$moved->data['code'] ?? null, $overhead->data['code'] ?? null])->toBe(['unclear_field', 'unclear_field'])
        ->and(($this->row)($cost))->toBe($before)
        ->and(($this->events)())->toBe([]);

    // Upřesnění zakázku vybere a nejasný údaj zmizí; potom jde přeřadit.
    expect(($this->run)(new ClarifyCost($cost, jobId: $this->scene->jobId))->ok())->toBeTrue()
        ->and(($this->correct)($cost, jobId: $this->otherJob)->ok())->toBeTrue()
        ->and(($this->row)($cost)['job_id'])->toBe($this->otherJob);
});

it('nejasná částka nákladu z fotky se opravou neposílá', function () {
    $file = $this->turns->photo(FileFixtures::png('nejasna-castka'));
    $created = ($this->run)(new RecordCost(CostOrigin::ReceiptPhoto, $file, null, 'Hornbach', '2026-11-20', null, null, null, ['total', 'currency']));

    expect(($this->correct)($created->data['cost_id'], 90000)->data['code'] ?? null)->toBe('unclear_field');
});

it('odmítne starou verzi a každá jiná změna nákladu verzi zvýší', function () {
    $cost = $this->turns->spoken(200000, 'cesta');
    $seen = ($this->row)($cost)['version'];
    expect(($this->run)(new CancelCost($cost))->ok())->toBeTrue()
        ->and(($this->run)(new RestoreCost($cost))->ok())->toBeTrue();

    $stale = ($this->run)(new CorrectCost($cost, $seen, 250000));

    expect($stale->outcome)->toBe(Outcome::Conflict)
        ->and(($this->row)($cost))->toMatchArray(['total' => 200000, 'version' => 3])
        ->and(($this->events)())->toBe([]);
});

it('doložení, oprava podle účtenky i odpojení fotky posouvají verzi, takže stará verze je konflikt', function () {
    $cost = $this->turns->spoken(200000, 'cesta');
    $file = $this->turns->photo(FileFixtures::png('doklad-verze'));
    $steps = [
        'doložení' => new AttachCostReceipt($cost, $file, 210000, 'CZK', 200000, 'CZK'),
        'oprava podle účtenky' => new CorrectCostFromReceipt($file, (string) Str::uuid7()),
        'odpojení' => new DetachCostReceipt($file),
    ];

    foreach ($steps as $step => $action) {
        $seen = ($this->row)($cost)['version'];
        expect(($this->run)($action)->ok())->toBeTrue($step)
            ->and(($this->row)($cost)['version'])->toBe($seen + 1, $step)
            ->and(($this->run)(new CorrectCost($cost, $seen, description: 'stará verze'))->outcome)->toBe(Outcome::Conflict, $step);
    }
    expect(($this->row)($cost)['description'])->toBe('cesta');
});

it('opakování bez změny verzi nezvýší', function () {
    $cost = $this->turns->spoken(200000, 'cesta');
    $file = $this->turns->photo(FileFixtures::png('doklad-opakovani'));
    $attach = new AttachCostReceipt($cost, $file, 200000, 'CZK', 200000, 'CZK');
    expect(($this->run)($attach)->ok())->toBeTrue();
    $version = ($this->row)($cost)['version'];

    $again = ($this->run)($attach);
    $clarified = ($this->run)(new ClarifyCost($cost, total: 200000));

    expect($again->data['already_attached'] ?? null)->toBeTrue()
        ->and($clarified->data['unchanged'] ?? null)->toBeTrue()
        ->and(($this->row)($cost)['version'])->toBe($version);
});

it('jeden poslaný údaj nejasný a druhý jistý: odmítne se celé volání a nic se nezapíše', function () {
    $file = $this->turns->photo(FileFixtures::png('nejasna-kombinace'));
    $created = ($this->run)(new RecordCost(CostOrigin::ReceiptPhoto, $file, $this->scene->jobId, 'Hornbach', '2026-11-20', null, null, null, ['total', 'currency']));
    $cost = $created->data['cost_id'];
    $before = ($this->row)($cost);

    $refused = ($this->correct)($cost, 90000, jobId: $this->otherJob);

    expect($refused->data['code'] ?? null)->toBe('unclear_field')
        ->and(($this->row)($cost))->toBe($before)
        ->and(($this->events)())->toBe([]);
});

it('opraví částku i s doloženou fotkou: fotka zůstane, verze se posune, rozdíl proti účtence je vidět a navazující akce skončí čistě', function () {
    $cost = $this->turns->spoken(200000, 'cesta');
    $file = $this->turns->photo(FileFixtures::png('doklad'));
    expect(($this->run)(new AttachCostReceipt($cost, $file, 210000, 'CZK', 200000, 'CZK'))->ok())->toBeTrue();
    $seen = ($this->row)($cost)['version'];

    $corrected = ($this->correct)($cost, 250000, description: 'cesta tam i zpět', jobId: $this->otherJob);

    expect($corrected->ok())->toBeTrue()
        ->and(($this->row)($cost))->toMatchArray(['total' => 250000, 'description' => 'cesta tam i zpět', 'job_id' => $this->otherJob, 'version' => $seen + 1])
        ->and(($this->row)($cost)['file_id'])->toBe($file);

    // Porovnání s dokladem čte částku živě: rozdíl proti účtence je vidět.
    $shown = app(ReceiptAttachmentFlow::class)->attached($this->scene->tradesman(), $this->scene->company->id, $file, $cost);
    expect($shown['comparison']->total ?? null)->toBe(250000)
        ->and($shown['comparison']->receiptTotal ?? null)->toBe(210000);

    // Oprava podle účtenky nepřepíše opravenou částku, odmítne ji čistě; odpojení ji nechá.
    $fromReceipt = ($this->run)(new CorrectCostFromReceipt($file, (string) Str::uuid7()));
    expect($fromReceipt->ok())->toBeFalse()
        ->and($fromReceipt->data['code'] ?? null)->toBe('amount_changed')
        ->and(($this->row)($cost)['total'])->toBe(250000);

    $detached = ($this->run)(new DetachCostReceipt($file));
    expect($detached->data)->toEqual(['cost_id' => $cost, 'amount_restored' => false])
        ->and(($this->row)($cost)['total'])->toBe(250000)
        ->and(($this->row)($cost)['file_id'])->toBeNull();
});

it('odmítne prázdný vstup, rozpornou zakázku a údaje mimo meze, nic se nezmění', function (array $input, string $code) {
    $cost = $this->turns->spoken(200000, 'cesta');
    $before = ($this->row)($cost);

    $refused = ($this->correct)($cost, ...$input);

    expect($refused->data['code'] ?? null)->toBe($code)
        ->and(($this->row)($cost))->toBe($before)
        ->and(($this->events)())->toBe([]);
})->with([
    'nic' => [[], 'nothing_to_correct'],
    'zakázka i režie' => [['jobId' => '0196a0a0-0000-7000-8000-000000000001', 'overhead' => true], 'invalid_job'],
    'nulová částka' => [['total' => 0], 'invalid_amount'],
    'obrovská částka' => [['total' => RecordCost::MAX_AMOUNT + 1], 'invalid_amount'],
    'budoucí datum' => [['purchasedOn' => '2026-11-24'], 'invalid_date'],
    'neplatné datum' => [['purchasedOn' => '2026-02-30'], 'invalid_date'],
    'prázdný popis' => [['description' => '   '], 'invalid_description'],
    'dlouhý popis' => [['description' => str_repeat('a', RecordCost::DESCRIPTION_LIMIT + 1)], 'invalid_description'],
]);

it('cizí zakázka a neznámý náklad jsou 404, cizí firma a člen bez vlastnictví se neprovedou', function () {
    $cost = $this->turns->spoken(200000, 'cesta');
    $version = ($this->row)($cost)['version'];
    $foreign = Appointments::scene(phone: '602999888');
    $member = Companies::user();
    Companies::addMember($this->scene->company, $member, 'member');

    expect(fn () => ($this->run)(new CorrectCost($cost, $version, jobId: $foreign->jobId)))->toThrow(ModelNotFoundException::class)
        ->and(fn () => ($this->run)(new CorrectCost('0196a0a0-0000-7000-8000-000000000001', 1, 250000)))->toThrow(ModelNotFoundException::class)
        ->and(fn () => CompanyActions::run($foreign->company, new CorrectCost($cost, $version, 250000), actor: $foreign->tradesman()))->toThrow(ModelNotFoundException::class);
    $byMember = CompanyActions::run($this->scene->company, new CorrectCost($cost, $version, 250000), actor: Actor::tradesman($this->scene->company->id, $member->id));

    expect($byMember->ok())->toBeFalse()
        ->and(($this->row)($cost))->toMatchArray(['total' => 200000, 'job_id' => $this->scene->jobId, 'version' => $version])
        ->and(($this->events)())->toBe([]);
});

it('upřesnění nejasného údaje a oprava jistého se neruší', function () {
    $file = $this->turns->photo(FileFixtures::png('nejasna'));
    $created = ($this->run)(new RecordCost(CostOrigin::ReceiptPhoto, $file, null, 'Hornbach', '2026-11-20', null, null, null, ['total', 'currency']));
    $cost = $created->data['cost_id'];

    expect(($this->run)(new ClarifyCost($cost, total: 90000, currency: 'CZK'))->ok())->toBeTrue()
        ->and(($this->row)($cost)['version'])->toBe(2)
        ->and(($this->correct)($cost, jobId: $this->otherJob)->ok())->toBeTrue()
        ->and(($this->row)($cost))->toMatchArray(['total' => 90000, 'job_id' => $this->otherJob, 'version' => 3]);
});
