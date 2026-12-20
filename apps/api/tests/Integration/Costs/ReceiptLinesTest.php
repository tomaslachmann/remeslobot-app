<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Image;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Text;
use App\Domain\Company\Company;
use App\Domain\Costs\Actions\AttachCostReceipt;
use App\Domain\Costs\Actions\CancelCost;
use App\Domain\Costs\Actions\DetachCostReceipt;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\Actions\RecordReceiptLines;
use App\Domain\Costs\Actions\RestoreCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Costs\Receipts\Lines\ReceiptLines;
use App\Domain\Costs\Receipts\Lines\ReceiptLinesReading;
use App\Domain\Costs\Receipts\ReceiptReader;
use App\Domain\Costs\Receipts\Receipts;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\CheckConstraints;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Files\FileFixtures;

/*
 * Položky účtenky pro přeúčtování (#1463) přes šev 3 (port modelu s fake modelem) a šev 1 (akce uložení položek):
 * přečtení jednou, stabilní identifikátory, nejasné údaje, zapsaná účtenka i doklad u nákladu z věty, izolace firem.
 * Náklad se čtením položek nemění. Co model z opravdové účtenky přečte, měří eval, ne tyto testy.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    FileFixtures::bindRetention();
    Queue::fake([ScanFileObject::class]);
});

/** @return array{Company, Actor} firma s vlastníkem, za kterého jedná řemeslník */
function linesOwner(string $name = 'Hájek podlahy'): array
{
    $company = Companies::create($name);
    $user = Companies::user();
    Companies::addMember($company, $user);

    return [$company, Actor::tradesman($company->id, $user->id)];
}

function linesPhoto(Company $company, string $suffix = 'uctenka'): string
{
    return app(Files::class)->storeTrusted(Actor::system($company->id), FileFixtures::stream(FileFixtures::png($suffix)), 'company', $company->id, 'communication');
}

/** Účtenka z fotky zapsaná jako náklad (#504); vrátí `[cost_id, file_id]`. */
function linesReceipt(Company $company, Actor $owner, string $suffix = 'uctenka'): array
{
    $photo = linesPhoto($company, $suffix);
    $result = CompanyActions::run($company, new RecordCost(CostOrigin::ReceiptPhoto, $photo, null, 'Hornbach Brno', '2026-11-20', 123450, 'CZK', null, []), actor: $owner);

    return [CompanyActions::string($result->data['cost_id'] ?? null, 'Účtenka se nezapsala.'), $photo];
}

/**
 * Položky, jak je opíše model (částky jako číslo, jak zní).
 *
 * @param  list<array<string, mixed>>|null  $lines
 */
function linesReply(?array $lines = null): Reply
{
    return Reply::withText(json_encode(['lines' => $lines ?? [
        ['name' => 'Lepidlo Ceresit CM 11, 25 kg', 'quantity' => 2, 'unit' => 'package', 'unit_price' => 389.9, 'total' => 779.8],
        ['name' => 'Spárovačka', 'quantity' => 1, 'unit' => 'piece', 'unit_price' => 454.7, 'total' => 454.7],
    ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
}

/** @return array<string, mixed> řádek nákladu, jak ho čtení položek nesmí změnit */
function linesCost(Company $company, string $cost): array
{
    return (array) CompanyContext::run($company->id, fn () => DB::table('costs')->where('id', $cost)->first(['total', 'currency', 'version', 'file_id', 'updated_at']));
}

it('přečte položky zapsané účtenky, uloží je pod nákladem se stabilním id a náklad nezmění', function () {
    [$company, $owner] = linesOwner();
    [$cost, $photo] = linesReceipt($company, $owner);
    $before = linesCost($company, $cost);
    $fake = FakeModel::swap([linesReply()]);

    $outcome = app(ReceiptLines::class)->read($owner, $photo);

    $ids = CompanyContext::run($company->id, fn () => DB::table('cost_receipt_lines')->orderBy('position')->pluck('id')->all());
    expect($outcome)->toMatchArray(['status' => ReceiptLines::LINES, 'cost_id' => $cost, 'cost' => app(Receipts::class)->cost($owner, $cost), 'lines' => [
        ['id' => $ids[0], 'position' => 1, 'name' => 'Lepidlo Ceresit CM 11, 25 kg', 'quantity' => '2', 'unit' => 'package', 'unit_price' => 38990, 'total' => 77980, 'unclear' => []],
        ['id' => $ids[1], 'position' => 2, 'name' => 'Spárovačka', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => 45470, 'total' => 45470, 'unclear' => []],
    ]])
        ->and($outcome['invocation_id'] ?? null)->toBeString()
        ->and(linesCost($company, $cost))->toBe($before)
        ->and(CompanyActions::count($company, 'costs'))->toBe(1)
        ->and(CompanyActions::events($company, 'cost.receipt_lines'))->toEqual([['type' => 'cost.receipt_lines_recorded', 'aggregate_id' => $cost, 'payload' => [
            'file_id' => $photo, 'line_ids' => $ids,
        ]]]);
    $prompt = $fake->prompts()[0];
    expect($prompt->purpose)->toBe(ReceiptReader::LINES_PURPOSE)
        ->and($prompt->tools)->toBe([])
        ->and($prompt->messages[0]->content)->toHaveCount(1)
        ->and($prompt->messages[0]->content[0])->toBeInstanceOf(Image::class)
        ->and(json_decode((string) $prompt->outputSchema?->schema, true)['properties']['lines']['items']['properties']['unit']['anyOf'])->toBe([
            ['type' => 'string', 'enum' => Unit::values(), 'description' => 'Jednotka množství; null, když na dokladu není nebo žádná nesedí.'], ['type' => 'null'],
        ]);
});

it('schéma odpovědi s výčtem u více typů port odmítne už při sestavení (poskytovatel ho vrací s HTTP 400)', function () {
    $schema = json_encode(StrictSchema::object(['unit' => ['type' => ['string', 'null'], 'enum' => ['piece', null]]]), StrictSchema::JSON_FLAGS);

    expect(fn () => new OutputSchema('lines', $schema))->toThrow(InvalidArgumentException::class, '/properties/unit')
        ->and(new OutputSchema('lines', ReceiptLinesReading::schema()))->toBeInstanceOf(OutputSchema::class);
});

it('opakované čtení vrátí tytéž položky a fotku znovu nečte', function () {
    [$company, $owner] = linesOwner();
    [, $photo] = linesReceipt($company, $owner);
    $fake = FakeModel::swap([linesReply()]);

    $first = app(ReceiptLines::class)->read($owner, $photo);
    $second = app(ReceiptLines::class)->read($owner, $photo);

    expect($second)->toBe(array_diff_key($first, ['invocation_id' => true]))
        ->and($fake->prompts())->toHaveCount(1)
        ->and(CompanyActions::count($company, 'cost_receipt_lines'))->toBe(2);
});

it('co model nepřečte nebo čemu kód nevěří, zůstane u položky prázdné a nejasné', function (array $line, array $stored) {
    [$company, $owner] = linesOwner();
    [, $photo] = linesReceipt($company, $owner);
    FakeModel::swap([linesReply([['name' => 'Lepidlo', 'quantity' => 2, 'unit' => 'package', 'unit_price' => 389.9, 'total' => 779.8, ...$line]])]);

    $read = app(ReceiptLines::class)->read($owner, $photo)['lines'][0] ?? [];

    expect(array_intersect_key($read, $stored + ['unclear' => true]))->toBe([...$stored, 'unclear' => array_keys($stored)]);
})->with([
    'název nečitelný' => [['name' => null], ['name' => null]],
    'název mimo latinku (#1209)' => [['name' => 'Клей'], ['name' => null]],
    'název bez písmene' => [['name' => ' - '], ['name' => null]],
    'název delší než položka dokladu' => [['name' => str_repeat('a', 501)], ['name' => null]],
    'množství nečitelné' => [['quantity' => null], ['quantity' => null]],
    'nulové množství' => [['quantity' => 0], ['quantity' => null]],
    'množství se čtyřmi desetinnými místy' => [['quantity' => 1.2345], ['quantity' => null]],
    'množství nad sloupec' => [['quantity' => 1.0e10], ['quantity' => null]],
    'jednotka nečitelná' => [['unit' => null], ['unit' => null]],
    'záporná cena za jednotku mimo meze nákladu' => [['unit_price' => -1.0e15], ['unit_price' => null]],
    'nulová cena celkem' => [['total' => 0], ['total' => null]],
    'cena se třemi desetinnými místy' => [['total' => 779.805], ['total' => null]],
    'vše nečitelné' => [['name' => null, 'quantity' => null, 'unit' => null, 'unit_price' => null, 'total' => null], ['name' => null, 'quantity' => null, 'unit' => null, 'unit_price' => null, 'total' => null]],
]);

it('sleva z účtenky je položka se zápornou částkou a součet položek sedí se zaplacenou částkou nákladu', function () {
    [$company, $owner] = linesOwner();
    [$cost, $photo] = linesReceipt($company, $owner);
    FakeModel::swap([linesReply([
        ['name' => 'Lepidlo Ceresit CM 11, 25 kg', 'quantity' => 2, 'unit' => 'package', 'unit_price' => 389.9, 'total' => 779.8],
        ['name' => 'Spárovačka', 'quantity' => 1, 'unit' => 'piece', 'unit_price' => 554.7, 'total' => 554.7],
        ['name' => 'Sleva věrnostní', 'quantity' => null, 'unit' => null, 'unit_price' => null, 'total' => -100],
    ])]);

    $lines = app(ReceiptLines::class)->read($owner, $photo)['lines'] ?? [];

    expect(array_map(fn (array $line): array => array_intersect_key($line, ['name' => true, 'unit_price' => true, 'total' => true]), $lines))->toBe([
        ['name' => 'Lepidlo Ceresit CM 11, 25 kg', 'unit_price' => 38990, 'total' => 77980],
        ['name' => 'Spárovačka', 'unit_price' => 55470, 'total' => 55470],
        ['name' => 'Sleva věrnostní', 'unit_price' => null, 'total' => -10000],
    ])
        ->and(array_sum(array_column($lines, 'total')))->toBe(linesCost($company, $cost)['total'])
        ->and(CompanyContext::run($company->id, fn () => DB::table('cost_receipt_lines')->where('position', 3)->value('total')))->toBe(-10000);
});

it('množství s desetinnou částí se uloží ve tvaru sloupce bez nul na konci', function () {
    [$company, $owner] = linesOwner();
    [, $photo] = linesReceipt($company, $owner);
    FakeModel::swap([linesReply([['name' => 'Lišta', 'quantity' => 2.5, 'unit' => 'metre', 'unit_price' => 100, 'total' => 250]])]);

    expect(app(ReceiptLines::class)->read($owner, $photo)['lines'][0]['quantity'] ?? null)->toBe('2.5');
});

it('doklad dodatečně připojený k nákladu z věty dává položky pod tím nákladem; po odpojení k němu nepatří', function () {
    [$company, $owner] = linesOwner();
    $spoken = CompanyActions::string(CompanyActions::run($company, new RecordCost(CostOrigin::Spoken, null, null, null, null, 123450, 'CZK', null, [], 'materiál'), actor: $owner)->data['cost_id'] ?? null, 'Náklad z věty se nezapsal.');
    $photo = linesPhoto($company);
    expect(CompanyActions::run($company, new AttachCostReceipt($spoken, $photo, 123450, 'CZK'), actor: $owner)->ok())->toBeTrue();
    FakeModel::swap([linesReply()]);

    expect(app(ReceiptLines::class)->read($owner, $photo))->toMatchArray(['status' => ReceiptLines::LINES, 'cost_id' => $spoken])
        ->and(CompanyActions::run($company, new DetachCostReceipt($photo), actor: $owner)->ok())->toBeTrue()
        ->and(app(ReceiptLines::class)->read($owner, $photo))->toBe(['status' => ReceiptLines::NOT_RECORDED])
        ->and(CompanyActions::run($company, new RecordReceiptLines($spoken, $photo, [['position' => 1, 'name' => 'x', 'quantity' => '1', 'unit' => null, 'unit_price' => null, 'total' => null, 'unclear' => ['unit', 'unit_price', 'total']]]), actor: $owner)->data)
        ->toMatchArray(['code' => 'receipt_lines_unavailable']);
});

it('akce položky téže fotky uloží jednou a u zrušeného nákladu je odmítne', function () {
    [$company, $owner] = linesOwner();
    [$cost, $photo] = linesReceipt($company, $owner);
    $lines = [['position' => 1, 'name' => 'Lepidlo', 'quantity' => '2', 'unit' => 'package', 'unit_price' => 38990, 'total' => 77980, 'unclear' => []]];
    $first = CompanyActions::run($company, new RecordReceiptLines($cost, $photo, $lines), actor: $owner)->data;

    expect(CompanyActions::run($company, new RecordReceiptLines($cost, $photo, $lines), actor: $owner)->data)->toBe([...$first, 'already_recorded' => true])
        ->and(CompanyActions::count($company, 'cost_receipt_lines'))->toBe(1)
        ->and(CompanyActions::run($company, new CancelCost($cost), actor: $owner)->ok())->toBeTrue()
        ->and(CompanyActions::run($company, new RecordReceiptLines($cost, $photo, [[...$lines[0], 'position' => 2]]), actor: $owner)->data)->toMatchArray(['code' => 'cost_cancelled'])
        ->and(CompanyActions::run($company, new RecordReceiptLines($cost, $photo, []), actor: $owner)->data)->toMatchArray(['code' => 'invalid_receipt_lines']);
});

it('náklad zrušený během čtení: po obnovení nové čtení s jinou odpovědí modelu položky uloží', function () {
    [$company, $owner] = linesOwner();
    [$cost, $photo] = linesReceipt($company, $owner);
    $fake = FakeModel::swap([function () use ($company, $owner, $cost) {
        CompanyActions::run($company, new CancelCost($cost), actor: $owner);

        return linesReply();
    }, linesReply([['name' => 'Silikon', 'quantity' => 3, 'unit' => 'piece', 'unit_price' => 150, 'total' => 450]])]);

    expect(app(ReceiptLines::class)->read($owner, $photo))->toBe(['status' => Receipts::COST_CANCELLED, 'cost_id' => $cost, 'cost' => app(Receipts::class)->cost($owner, $cost)])
        ->and(CompanyActions::run($company, new RestoreCost($cost), actor: $owner)->ok())->toBeTrue()
        ->and(app(ReceiptLines::class)->read($owner, $photo))->toMatchArray(['status' => ReceiptLines::LINES, 'cost_id' => $cost])
        ->and(CompanyContext::run($company->id, fn () => DB::table('cost_receipt_lines')->pluck('name')->all()))->toBe(['Silikon'])
        ->and($fake->prompts())->toHaveCount(2);
});

it('dvě souběžná čtení téže fotky uloží položky jednou a obě vrátí ty první', function () {
    [$company, $owner] = linesOwner();
    [, $photo] = linesReceipt($company, $owner);
    $parallel = null;
    FakeModel::swap([function () use ($owner, $photo, &$parallel) {
        $parallel = app(ReceiptLines::class)->read($owner, $photo);

        return linesReply();
    }, linesReply([['name' => 'Silikon', 'quantity' => 3, 'unit' => 'piece', 'unit_price' => 150, 'total' => 450]])]);

    $outcome = app(ReceiptLines::class)->read($owner, $photo);

    expect(CompanyContext::run($company->id, fn () => DB::table('cost_receipt_lines')->pluck('name')->all()))->toBe(['Silikon'])
        ->and($outcome['lines'] ?? null)->toBe($parallel['lines'] ?? [])
        ->and($outcome['status'])->toBe(ReceiptLines::LINES);
});

it('bez nákladu, u zrušeného nákladu a pro člena se nic nečte ani neuloží', function (Closure $prepare, string $status) {
    [$company, $owner] = linesOwner();
    $fake = FakeModel::swap([linesReply()]);
    [$actor, $photo] = $prepare($company, $owner);

    expect(app(ReceiptLines::class)->read($actor, $photo)['status'])->toBe($status)
        ->and($fake->prompts())->toBe([])
        ->and(CompanyActions::count($company, 'cost_receipt_lines'))->toBe(0);
})->with([
    'fotka bez nákladu' => [fn (Company $company, Actor $owner) => [$owner, linesPhoto($company)], ReceiptLines::NOT_RECORDED],
    'zrušený náklad' => [function (Company $company, Actor $owner) {
        [$cost, $photo] = linesReceipt($company, $owner);
        CompanyActions::run($company, new CancelCost($cost), actor: $owner);

        return [$owner, $photo];
    }, Receipts::COST_CANCELLED],
    'člen' => [function (Company $company, Actor $owner) {
        [, $photo] = linesReceipt($company, $owner);
        $member = Companies::user();
        Companies::addMember($company, $member, 'member');

        return [Actor::assistantFor($company->id, $member->id), $photo];
    }, Receipts::OWNER_REQUIRED],
    'fotka jiné firmy' => [function (Company $company, Actor $owner) {
        [$other, $otherOwner] = linesOwner('Novák instalace');

        return [$owner, linesReceipt($other, $otherOwner)[1]];
    }, ReceiptLines::NOT_RECORDED],
]);

it('nepoužitelné čtení nic neuloží, nese údaje nákladu a další požadavek čte znovu', function (Reply|Closure $reply, string $status) {
    [$company, $owner] = linesOwner();
    [$cost, $photo] = linesReceipt($company, $owner);
    $fake = FakeModel::swap([$reply, linesReply()]);

    expect(app(ReceiptLines::class)->read($owner, $photo))->toBe(['status' => $status, 'cost_id' => $cost, 'cost' => app(Receipts::class)->cost($owner, $cost)])
        ->and(CompanyActions::count($company, 'cost_receipt_lines'))->toBe(0)
        ->and(app(ReceiptLines::class)->read($owner, $photo)['status'])->toBe(ReceiptLines::LINES)
        ->and($fake->prompts())->toHaveCount(2);
})->with([
    'žádná položka' => [fn () => linesReply([]), ReceiptLines::NO_LINES],
    'výpadek modelu' => [fn () => fn (Prompt $prompt) => throw ModelFailed::because('Výpadek.'), Receipts::UNREADABLE],
    'uříznutá odpověď' => [fn () => new Reply([new Text('{"lines":')], StopReason::MaxTokens), Receipts::UNREADABLE],
    'položka není objekt' => [fn () => Reply::withText('{"lines":["Lepidlo"]}'), Receipts::UNREADABLE],
    'název není text' => [fn () => linesReply([['name' => 12, 'quantity' => 1, 'unit' => null, 'unit_price' => null, 'total' => null]]), Receipts::UNREADABLE],
    'víc položek, než účtenka unese' => [fn () => linesReply(array_fill(0, ReceiptLinesReading::MAX_LINES + 1, ['name' => 'Šroub', 'quantity' => 1, 'unit' => 'piece', 'unit_price' => 1, 'total' => 1])), Receipts::UNREADABLE],
]);

it('RLS a CHECKy: firma B položky firmy A nevidí ani nezapíše a databáze drží meze i mimo akci', function () {
    [$a, $owner] = linesOwner();
    [$b] = linesOwner('Novák instalace');
    [$cost, $photo] = linesReceipt($a, $owner);
    FakeModel::swap([linesReply()]);
    app(ReceiptLines::class)->read($owner, $photo);
    $row = fn (array $overrides = []) => ['id' => (string) Str::uuid7(), 'company_id' => $a->id, 'cost_id' => $cost, 'file_id' => $photo, 'position' => 9, 'created_at' => now(), ...$overrides];

    expect(CompanyActions::count($b, 'cost_receipt_lines'))->toBe(0)
        ->and(CompanyActions::count($a, 'cost_receipt_lines'))->toBe(2)
        ->and(CheckConstraints::values('cost_receipt_lines_unit_check'))->toEqualCanonicalizing(Unit::values())
        ->and(fn () => CompanyActions::run($b, new InsertRow('cost_receipt_lines', $row())))->toThrow(QueryException::class, 'row-level security')
        ->and(fn () => CompanyContext::run($a->id, fn () => DB::table('cost_receipt_lines')->insert($row())))->toThrow(QueryException::class)
        ->and(fn () => CompanyActions::run($a, new InsertRow('cost_receipt_lines', $row(['position' => 1]))))->toThrow(QueryException::class, 'unique')
        ->and(fn () => CompanyActions::run($a, new InsertRow('cost_receipt_lines', $row(['total' => 0]))))->toThrow(QueryException::class, 'cost_receipt_lines_amounts_check')
        ->and(fn () => CompanyActions::run($a, new InsertRow('cost_receipt_lines', $row(['quantity' => 0]))))->toThrow(QueryException::class, 'cost_receipt_lines_quantity_check')
        ->and(fn () => CompanyActions::run($a, new InsertRow('cost_receipt_lines', $row(['unit' => 'bm']))))->toThrow(QueryException::class, 'cost_receipt_lines_unit_check')
        ->and(fn () => CompanyActions::run($a, new InsertRow('cost_receipt_lines', $row(['file_id' => linesPhoto($b)]))))->toThrow(QueryException::class, 'foreign key');
});
