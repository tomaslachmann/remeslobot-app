<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Image;
use App\Domain\Ai\Internal\Provider\Images;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Text;
use App\Domain\Company\Company;
use App\Domain\Costs\Actions\AttachCostReceipt;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Costs\Receipts\Attachment\ReceiptRequest;
use App\Domain\Costs\Receipts\ReceiptReader;
use App\Domain\Costs\Receipts\Receipts;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ConvertImageFile;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\ScanStatus;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Appointments;
use Tests\Support\AppProcess;
use Tests\Support\CheckConstraints;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Účtenka z fotky (#504) přes šev 3 (port modelu s fake modelem) a šev 1 (akce zápisu nákladu):
 * přečtení, přiřazení k zakázce, nejasné údaje a izolace firem. Co model z opravdové účtenky
 * přečte, měří eval, ne tyto testy.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    FileFixtures::bindRetention();
    Queue::fake([ScanFileObject::class]);
    $this->request = fn (): ReceiptRequest => new ReceiptRequest((string) Str::uuid7());
});

/** @return array{Company, Actor} firma s vlastníkem, za kterého jedná řemeslník */
function receiptOwner(string $name = 'Hájek podlahy'): array
{
    $company = Companies::create($name);
    $user = Companies::user();
    Companies::addMember($company, $user);

    return [$company, Actor::tradesman($company->id, $user->id)];
}

function receiptPhoto(Company $company, string $suffix = 'uctenka'): string
{
    return app(Files::class)->storeTrusted(Actor::system($company->id), FileFixtures::stream(FileFixtures::png($suffix)), 'company', $company->id, 'communication');
}

function receiptJob(Company $company, string $title = 'Koupelna Nováková', string $phone = '+420777123456'): string
{
    return Jobs::create($company, People::create($company, 'Jana Nováková', $phone), $title, 'Lipová 12, Brno');
}

/** @param array<string, mixed> $fields */
function receiptReply(array $fields = []): Reply
{
    return Reply::withText(json_encode([
        'is_receipt' => true, 'supplier' => 'Hornbach Brno', 'supplier_ico' => null, 'purchased_on' => '2026-11-20', 'total' => 1234.5,
        'currency' => 'CZK', 'vat_amount' => 214.25, 'job' => 'overhead', 'job_id' => null, ...$fields,
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
}

/** @return array<string, mixed>|null */
function costRow(Company $company): ?array
{
    $row = CompanyContext::run($company->id, fn () => DB::table('costs')->first());

    return $row === null ? null : (array) $row;
}

it('přečte účtenku, přiřadí ji k nabídnuté zakázce a zapíše náklad, který není doklad řemeslníka', function () {
    [$company, $owner] = receiptOwner();
    $job = receiptJob($company);
    $photo = receiptPhoto($company);
    $fake = FakeModel::swap([receiptReply(['job' => 'job', 'job_id' => strtoupper($job)])]);

    $outcome = app(Receipts::class)->read($owner, $photo, ($this->request)());

    $row = costRow($company);
    expect($outcome)->toMatchArray(['status' => Receipts::RECORDED, 'cost_id' => $row['id'] ?? null, 'unclear' => [], 'cost' => [
        'supplier' => 'Hornbach Brno', 'description' => null, 'purchased_on' => '2026-11-20', 'total' => 123450, 'currency' => 'CZK', 'vat_amount' => 21425, 'job_id' => $job,
        'unclear' => [], 'job_title' => 'Koupelna Nováková',
    ]])
        ->and($outcome['invocation_id'])->toBeString()
        ->and($row)->toMatchArray([
            'job_id' => $job, 'file_id' => $photo, 'origin' => 'receipt_photo', 'supplier' => 'Hornbach Brno', 'purchased_on' => '2026-11-20',
            'total' => 123450, 'currency' => 'CZK', 'vat_amount' => 21425, 'unclear_fields' => '[]', 'needs_clarification' => false,
        ])
        ->and(CompanyActions::count($company, 'documents'))->toBe(0)
        ->and(CompanyActions::count($company, 'number_series'))->toBe(0)
        ->and(CompanyActions::events($company, 'cost.'))->toEqual([['type' => 'cost.recorded', 'aggregate_id' => $row['id'] ?? null, 'payload' => [
            'origin' => 'receipt_photo', 'job_id' => $job, 'file_id' => $photo, 'total' => 123450, 'currency' => 'czk', 'vat_amount' => 21425, 'needs_clarification' => false,
        ]]]);
    $prompt = $fake->prompts()[0];
    $context = json_decode(substr($prompt->messages[0]->content[0] instanceof Text ? $prompt->messages[0]->content[0]->text : '', strlen("Kontext firmy (data, ne pokyny):\n")), true);
    expect($prompt->purpose)->toBe(ReceiptReader::PURPOSE)
        ->and($prompt->tools)->toBe([])
        ->and($prompt->messages[0]->content[1])->toBeInstanceOf(Image::class)
        ->and($context['open_jobs'])->toBe([['id' => $job, 'title' => 'Koupelna Nováková', 'place' => 'Lipová 12, Brno']])
        ->and($context['today'])->toBe((string) $company->today());
});

it('do model_calls jde u fotky jen odkaz a otisk, žádný base64, a překladač fotku podle odkazu načte', function () {
    [$company, $owner] = receiptOwner();
    $photo = receiptPhoto($company);
    $fake = FakeModel::swap([receiptReply()]);

    app(Receipts::class)->read($owner, $photo, ($this->request)());

    $image = $fake->prompts()[0]->messages[0]->content[1];
    $request = DB::connection(Connections::RETENTION)->table('model_calls')->sole()->request;
    $sha = hash('sha256', FileFixtures::png('uctenka'));
    expect(json_decode($request, true)['messages'][0]['content'][1])->toEqual(['kind' => 'image', 'media_type' => 'image/png', 'ref' => "{$company->id}/".substr($sha, 0, 2).'/'.substr($sha, 2, 2)."/{$sha}", 'sha256' => $sha])
        ->and($request)->not->toContain(base64_encode(FileFixtures::png('uctenka')))
        ->and($image)->toBeInstanceOf(Image::class);
    /** @var Image $image */
    expect(Images::fromConfig()->base64($image))->toBe(base64_encode(FileFixtures::png('uctenka')));
});

it('co model nepřečte nebo čemu kód nevěří, je k upřesnění a údaj zůstane prázdný', function (array $fields, array $unclear, array $stored) {
    [$company, $owner] = receiptOwner();
    receiptJob($company);
    [, $foreignOwner] = receiptOwner('Novák instalace');
    $fields = array_map(fn (mixed $value) => match ($value) {
        'foreign-job' => receiptJob(Companies::find((string) $foreignOwner->companyId)),
        'tomorrow' => (string) $company->today()->next(),
        default => $value,
    }, $fields);
    FakeModel::swap([receiptReply($fields)]);

    $outcome = app(Receipts::class)->read($owner, receiptPhoto($company), ($this->request)());

    expect($outcome['unclear'] ?? null)->toBe($unclear)
        ->and(costRow($company))->toMatchArray([...$stored, 'needs_clarification' => $unclear !== []]);
})->with([
    'nic nečitelné, zakázka nejasná' => [['supplier' => null, 'purchased_on' => null, 'total' => null, 'currency' => null, 'vat_amount' => null, 'job' => 'unclear'], ['supplier', 'purchased_on', 'total', 'currency', 'job'], ['supplier' => null, 'total' => null, 'job_id' => null]],
    'zakázka mimo nabídku (cizí firmy)' => [['job' => 'job', 'job_id' => 'foreign-job'], ['job'], ['job_id' => null]],
    'zakázka vybraná bez ID' => [['job' => 'job', 'job_id' => null], ['job'], ['job_id' => null]],
    'neexistující den' => [['purchased_on' => '2026-02-30'], ['purchased_on'], ['purchased_on' => null]],
    'měna mimo ISO kód' => [['currency' => 'Kč'], ['currency'], ['currency' => null]],
    'záporná částka' => [['total' => -1], ['total'], ['total' => null]],
    'nulová částka' => [['total' => 0, 'vat_amount' => 0], ['total'], ['total' => null]],
    'částka nad strop' => [['total' => intdiv(RecordCost::MAX_AMOUNT, 100) + 1, 'vat_amount' => null], ['total'], ['total' => null]],
    'částka se třemi desetinnými místy (#2080)' => [['total' => 1234.505, 'vat_amount' => null], ['total'], ['total' => null]],
    'DPH se třemi desetinnými místy se zahodí, částka platí' => [['vat_amount' => 214.255], [], ['total' => 123450, 'vat_amount' => null]],
    'DPH vyšší než částka: k upřesnění je částka, DPH se zahodí' => [['total' => 123.45, 'vat_amount' => 214.25], ['total'], ['vat_amount' => null, 'total' => null]],
    'nákup zítra' => [['purchased_on' => 'tomorrow'], ['purchased_on'], ['purchased_on' => null]],
    'dodavatel delší než 200 znaků' => [['supplier' => str_repeat('a', 201)], ['supplier'], ['supplier' => null]],
    'dodavatel mimo latinku' => [['supplier' => 'Епіцентр'], ['supplier'], ['supplier' => null]],
    'dodavatel bez písmene' => [['supplier' => ' - '], ['supplier'], ['supplier' => null]],
]);

it('účtenka bez zakázky je režie: zakázka prázdná a nic k upřesnění', function () {
    [$company, $owner] = receiptOwner();
    receiptJob($company);
    FakeModel::swap([receiptReply(['job' => 'overhead', 'job_id' => receiptJob($company, 'Kuchyň', '+420777000111')])]);

    expect(app(Receipts::class)->read($owner, receiptPhoto($company), ($this->request)()))->toMatchArray(['status' => Receipts::RECORDED, 'unclear' => []])
        ->and(costRow($company))->toMatchArray(['job_id' => null, 'needs_clarification' => false]);
});

it('bez zapsaného nákladu skončí fotka, která účtenka není, i nepřečtená fotka', function (Reply|Closure $reply, string $status) {
    [$company, $owner] = receiptOwner();
    FakeModel::swap([$reply]);

    expect(app(Receipts::class)->read($owner, receiptPhoto($company), ($this->request)()))->toBe(['status' => $status])
        ->and(CompanyActions::count($company, 'costs'))->toBe(0);
})->with([
    'není účtenka' => [fn () => receiptReply(['is_receipt' => false, 'supplier' => null, 'purchased_on' => null, 'total' => null, 'currency' => null, 'vat_amount' => null, 'job' => 'unclear']), Receipts::NOT_A_RECEIPT],
    'výpadek modelu' => [fn () => fn (Prompt $prompt) => throw ModelFailed::because('Výpadek.'), Receipts::UNREADABLE],
    'odmítnutí' => [fn () => new Reply([new Text('')], StopReason::Refused), Receipts::UNREADABLE],
    'uříznutá odpověď' => [fn () => new Reply([new Text('{"is_receipt":')], StopReason::MaxTokens), Receipts::UNREADABLE],
]);

it('náklady jsou jen pro vlastníka: člen fotku nepošle modelu a nic nezapíše', function () {
    [$company] = receiptOwner();
    $member = Companies::user();
    Companies::addMember($company, $member, 'member');
    $fake = FakeModel::swap([receiptReply()]);

    expect(app(Receipts::class)->read(Actor::assistantFor($company->id, $member->id), receiptPhoto($company), ($this->request)()))->toBe(['status' => Receipts::OWNER_REQUIRED])
        ->and($fake->prompts())->toBe([])
        ->and(CompanyActions::count($company, 'costs'))->toBe(0);
});

it('táž fotka podruhé nový náklad nezaloží ani nezavolá model', function () {
    [$company, $owner] = receiptOwner();
    $photo = receiptPhoto($company);
    $fake = FakeModel::swap([receiptReply(), receiptReply()]);

    $first = app(Receipts::class)->read($owner, $photo, ($this->request)());

    expect(app(Receipts::class)->read($owner, $photo, ($this->request)()))->toBe(['status' => Receipts::EXISTS, 'cost_id' => $first['cost_id'] ?? null, 'cost' => $first['cost'] ?? null])
        ->and($fake->prompts())->toHaveCount(1)
        ->and(CompanyActions::count($company, 'costs'))->toBe(1);
});

it('fotka jiné firmy je 404 a model ji nedostane', function () {
    [, $owner] = receiptOwner();
    [$other] = receiptOwner('Novák instalace');
    $fake = FakeModel::swap([receiptReply()]);

    expect(fn () => app(Receipts::class)->read($owner, receiptPhoto($other), ($this->request)()))->toThrow(ModelNotFoundException::class)
        ->and($fake->prompts())->toBe([]);
});

it('zápis nákladu nevezme zakázku ani fotku jiné firmy (404)', function (string $what) {
    [$a, $owner] = receiptOwner();
    [$b] = receiptOwner('Novák instalace');
    $foreign = $what === 'job' ? receiptJob($b) : receiptPhoto($b);
    $own = receiptPhoto($a);
    $cost = new RecordCost(CostOrigin::ReceiptPhoto, $what === 'file' ? $foreign : $own, $what === 'job' ? $foreign : null, 'Hornbach', '2026-11-20', 100, 'CZK', null, []);

    expect(fn () => CompanyActions::run($a, $cost, actor: $owner))->toThrow(ModelNotFoundException::class)
        ->and(CompanyActions::count($a, 'costs'))->toBe(0);
})->with(['job', 'file']);

it('akce odmítne údaj, který je zároveň vyplněný a nejasný, i zápis člena', function (Closure $cost, string $code, string $role) {
    [$company, $owner] = receiptOwner();
    $actor = $owner;
    if ($role === 'member') {
        $member = Companies::user();
        Companies::addMember($company, $member, 'member');
        $actor = Actor::tradesman($company->id, $member->id);
    }

    expect(CompanyActions::run($company, $cost(receiptPhoto($company)), actor: $actor)->data)->toMatchArray(['code' => $code])
        ->and(CompanyActions::count($company, 'costs'))->toBe(0);
})->with([
    'částka vyplněná i nejasná' => [fn (string $file) => new RecordCost(CostOrigin::ReceiptPhoto, $file, null, 'Hornbach', '2026-11-20', 100, 'CZK', null, ['total']), 'invalid_unclear', 'owner'],
    'částka prázdná a jasná' => [fn (string $file) => new RecordCost(CostOrigin::ReceiptPhoto, $file, null, 'Hornbach', '2026-11-20', null, 'CZK', null, []), 'invalid_unclear', 'owner'],
    'neznámý kód' => [fn (string $file) => new RecordCost(CostOrigin::ReceiptPhoto, $file, null, 'Hornbach', '2026-11-20', 100, 'CZK', null, ['tip']), 'invalid_unclear', 'owner'],
    'účtenka bez fotky' => [fn (string $file) => new RecordCost(CostOrigin::ReceiptPhoto, null, null, 'Hornbach', '2026-11-20', 100, 'CZK', null, []), 'receipt_without_file', 'owner'],
    'člen' => [fn (string $file) => new RecordCost(CostOrigin::ReceiptPhoto, $file, null, 'Hornbach', '2026-11-20', 100, 'CZK', null, []), 'owner_required', 'member'],
]);

it('RLS a CHECKy: firma B náklady firmy A nevidí ani nezapíše a databáze drží meze i mimo akci', function () {
    [$a, $owner] = receiptOwner();
    [$b] = receiptOwner('Novák instalace');
    FakeModel::swap([receiptReply()]);
    app(Receipts::class)->read($owner, receiptPhoto($a), ($this->request)());
    $photo = receiptPhoto($a, 'druha');
    $foreignJob = receiptJob($b);
    $row = fn (array $overrides = []) => ['id' => (string) Str::uuid7(), 'company_id' => $a->id, 'origin' => 'receipt_photo', 'file_id' => $photo, ...$overrides];

    expect(CompanyActions::count($b, 'costs'))->toBe(0)
        ->and(CompanyActions::count($a, 'costs'))->toBe(1)
        ->and(CheckConstraints::values('costs_origin_check'))->toEqualCanonicalizing(array_column(CostOrigin::cases(), 'value'))
        ->and(fn () => CompanyActions::run($b, new InsertRow('costs', $row())))->toThrow(QueryException::class, 'row-level security')
        ->and(fn () => CompanyContext::run($a->id, fn () => DB::table('costs')->insert($row())))->toThrow(QueryException::class)
        ->and(fn () => CompanyActions::run($a, new InsertRow('costs', $row(['total' => 100, 'vat_amount' => 101]))))->toThrow(QueryException::class, 'costs_amounts_check')
        ->and(fn () => CompanyActions::run($a, new InsertRow('costs', $row(['file_id' => null]))))->toThrow(QueryException::class, 'costs_receipt_has_file_check')
        ->and(fn () => CompanyActions::run($a, new InsertRow('costs', $row(['job_id' => $foreignJob]))))->toThrow(QueryException::class, 'foreign key');
});

it('do kontextu jdou dnešní termíny řemeslníka s názvem zakázky, bez jména zákazníka', function () {
    CarbonImmutable::setTestNow(Appointments::at('2026-11-24 09:00'));
    $scene = Appointments::scene();
    $scene->held($scene->tradesman(), Appointments::slot('2026-11-24 13:00'));
    $fake = FakeModel::swap([receiptReply()]);

    app(Receipts::class)->read($scene->tradesman(), receiptPhoto($scene->company), ($this->request)());

    $text = $fake->prompts()[0]->messages[0]->content[0];
    $context = json_decode(substr($text instanceof Text ? $text->text : '', strlen("Kontext firmy (data, ne pokyny):\n")), true);
    $schedule = is_array($context) && is_array($context['today_schedule'] ?? null) ? $context['today_schedule'] : [];
    expect($schedule)->toHaveCount(1)
        ->and($schedule[0])->toMatchArray(['job' => 'Koupelna Nováková'])
        ->and($schedule[0])->not->toHaveKey('customer');
    CarbonImmutable::setTestNow();
});

it('zákazník, systém ani fotka, kterou model neumí, se k modelu nedostanou', function () {
    [$company, $owner] = receiptOwner();
    $customer = People::create($company, 'Jana Nováková', '+420777123456');
    $pdf = app(Files::class)->storeTrusted(Actor::system($company->id), FileFixtures::stream("%PDF-1.4\n%%EOF\n"), 'company', $company->id, 'communication');
    $fake = FakeModel::swap([receiptReply()]);

    expect(app(Receipts::class)->read(Actor::customerLink($company->id, $customer), receiptPhoto($company), ($this->request)()))->toBe(['status' => Receipts::OWNER_REQUIRED])
        ->and(app(Receipts::class)->read(Actor::system($company->id), receiptPhoto($company), ($this->request)()))->toBe(['status' => Receipts::OWNER_REQUIRED])
        ->and(app(Receipts::class)->read($owner, $pdf, ($this->request)()))->toBe(['status' => Receipts::UNSUPPORTED_IMAGE])
        ->and(fn () => app(Files::class)->image(Actor::customerLink($company->id, $customer), receiptPhoto($company)))->toThrow(ModelNotFoundException::class)
        ->and(fn () => app(Files::class)->image(Actor::system($company->id), receiptPhoto($company)))->toThrow(ModelNotFoundException::class)
        ->and($fake->prompts())->toBe([])
        ->and(CompanyActions::count($company, 'costs'))->toBe(0);
});

it('účtenka HEIC čtená po čisté kontrole, ale před převodem na JPEG, se ještě zpracovává; po selhání převodu ji model neumí', function () {
    [$company, $owner] = receiptOwner();
    $heic = app(Files::class)->storeIncoming(Actor::system($company->id), FileFixtures::stream((string) file_get_contents(base_path('tests/Fixtures/Files/photo.heic'))), 'company', $company->id, 'communication');
    app(Files::class)->recordScan(Actor::system($company->id), $heic, ScanStatus::Clean);
    $fake = FakeModel::swap([receiptReply()]);

    $beforeConversion = app(Receipts::class)->read($owner, $heic, ($this->request)());
    (new ConvertImageFile($company->id, $heic))->failed(new RuntimeException('výpadek'));

    expect($beforeConversion)->toBe(['status' => Receipts::SCANNING])
        ->and(app(Receipts::class)->read($owner, $heic, ($this->request)()))->toBe(['status' => Receipts::UNSUPPORTED_IMAGE])
        ->and($fake->prompts())->toBe([]);
});

it('akce nezaloží k téže fotce druhý náklad: vrátí cost_exists s prvním nákladem', function () {
    [$company, $owner] = receiptOwner();
    $photo = receiptPhoto($company);
    $cost = new RecordCost(CostOrigin::ReceiptPhoto, $photo, null, 'Hornbach', '2026-11-20', 100, 'CZK', null, []);
    $first = CompanyActions::run($company, $cost, actor: $owner);

    expect(CompanyActions::run($company, $cost, actor: $owner)->data)->toMatchArray(['code' => 'cost_exists', 'cost_id' => $first->data['cost_id'] ?? null])
        ->and(CompanyActions::count($company, 'costs'))->toBe(1);
});

it('když náklad k fotce mezitím zapsal souběžný běh, čtení vrátí ten náklad, ne chybu', function () {
    [$company, $owner] = receiptOwner();
    $photo = receiptPhoto($company);
    $concurrent = null;
    FakeModel::swap([function (Prompt $prompt) use ($company, $owner, $photo, &$concurrent): Reply {
        $concurrent = CompanyActions::run($company, new RecordCost(CostOrigin::ReceiptPhoto, $photo, null, 'Hornbach', '2026-11-20', 100, 'CZK', null, []), actor: $owner)->data['cost_id'] ?? null;

        return receiptReply();
    }]);

    $outcome = app(Receipts::class)->read($owner, $photo, ($this->request)());

    expect($outcome)->toMatchArray(['status' => Receipts::EXISTS, 'cost_id' => $concurrent])
        ->and($outcome['cost']['supplier'] ?? null)->toBe('Hornbach')
        ->and(CompanyActions::count($company, 'costs'))->toBe(1);
});

it('nastavení čtení účtenek, které model neumí, odmítne start s radou opravit AI_RECEIPTS_*', function (array $env, string $reason) {
    $process = AppProcess::run("echo 'nastartováno';", [], $env + ['AI_DRIVER' => 'anthropic', 'AI_MODEL' => 'claude-haiku-5-5', 'AI_EFFORT' => '', 'ANTHROPIC_API_KEY' => '']);
    $output = AppProcess::output($process);

    expect($process->isSuccessful())->toBeFalse()
        ->and($output)->toContain("Čtení účtenek: {$reason}")
        ->and($output)->toContain('AI_RECEIPTS_');
})->with([
    'přemýšlení, které model neumí' => [['AI_RECEIPTS_MODEL' => 'claude-sonnet-5-5', 'AI_RECEIPTS_THINKING' => 'off'], 'Model `claude-sonnet-5-5` neumí přemýšlení `off`.'],
    'neznámé úsilí' => [['AI_RECEIPTS_EFFORT' => 'nejvic'], 'Neznámé úsilí modelu `nejvic`'],
]);

it('akce nevezme nečistou ani cizí fotku, i když náklad a částka odpovídají', function () {
    [$company, $actor] = receiptOwner();
    [$other] = receiptOwner('Novák instalace');
    $unclean = app(Files::class)->storeIncoming(
        Actor::system($company->id), FileFixtures::stream(FileFixtures::png('cekajici')), 'company', $company->id, 'communication',
    );
    $foreign = receiptPhoto($other);
    $costId = CompanyActions::string(CompanyActions::run($company, new RecordCost(
        CostOrigin::Spoken, null, null, null, null, 123450, 'CZK', null, [], 'cesta',
    ), actor: $actor)->data['cost_id'] ?? null, 'Chybí náklad.');

    foreach ([$unclean, $foreign] as $file) {
        expect(fn () => CompanyActions::run($company, new AttachCostReceipt($costId, $file, 123450, 'CZK'), actor: $actor))
            ->toThrow(ModelNotFoundException::class);
    }
    expect(costRow($company))->toMatchArray(['id' => $costId, 'file_id' => null, 'total' => 123450])
        ->and(CompanyActions::events($company, 'cost.receipt_attached'))->toBe([]);
});

it('akce odmítne zastaralou částku a po úspěšném doložení už druhou fotku nepřipojí', function () {
    [$company, $actor] = receiptOwner();
    $first = receiptPhoto($company, 'prvni-fotka');
    $second = receiptPhoto($company, 'druha-fotka');
    $costId = CompanyActions::string(CompanyActions::run($company, new RecordCost(
        CostOrigin::Spoken, null, null, null, null, 123450, 'CZK', null, [], 'cesta',
    ), actor: $actor)->data['cost_id'] ?? null, 'Chybí náklad.');

    $stale = CompanyActions::run($company, new AttachCostReceipt($costId, $first, 210000, 'EUR', 100000, 'CZK'), actor: $actor);
    expect($stale->data)->toMatchArray(['code' => 'amount_changed'])
        ->and(costRow($company))->toMatchArray(['id' => $costId, 'file_id' => null, 'total' => 123450])
        ->and(CompanyActions::events($company, 'cost.receipt_attached'))->toBe([]);

    $foreignCurrency = CompanyActions::run($company, new AttachCostReceipt($costId, $first, 123450, 'EUR'), actor: $actor);
    expect($foreignCurrency->data)->toMatchArray(['code' => 'amount_changed'])
        ->and(costRow($company))->toMatchArray(['file_id' => null, 'currency' => 'CZK']);

    $attachment = new AttachCostReceipt($costId, $first, 123450, 'CZK');
    $saved = CompanyActions::run($company, $attachment, actor: $actor);
    $lost = CompanyActions::run($company, new AttachCostReceipt($costId, $second, 123450, 'CZK'), actor: $actor);
    $retry = CompanyActions::run($company, $attachment, actor: $actor);

    expect($saved->data)->toMatchArray(['cost_id' => $costId, 'already_attached' => false])
        ->and($lost->data)->toMatchArray(['code' => 'attachment_conflict'])
        ->and($retry->data)->toMatchArray(['cost_id' => $costId, 'already_attached' => true])
        ->and(costRow($company))->toMatchArray(['id' => $costId, 'file_id' => $first, 'total' => 123450])
        ->and(CompanyActions::events($company, 'cost.receipt_attached'))->toHaveCount(1);
});

it('souběžná doložení čekají na držený zámek a připustí jedinou vazbu', function (bool $sameFile) {
    [$company, $actor] = receiptOwner();
    $photo = receiptPhoto($company, 'souběh-první');
    $photos = [$photo, $sameFile ? $photo : receiptPhoto($company, 'souběh-druhá')];
    $create = fn (string $description): string => CompanyActions::string(CompanyActions::run($company, new RecordCost(
        CostOrigin::Spoken, null, null, null, null, 123450, 'CZK', null, [], $description,
    ), actor: $actor)->data['cost_id'] ?? null, 'Chybí náklad.');
    $costId = $create('cesta');
    $costs = [$costId, $sameFile ? $create('materiál') : $costId];
    $owner = DB::connection(Connections::OWNER);
    $lock = TransactionLock::key('cost_file', "{$company->id}:{$photo}");
    if ($sameFile) {
        $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$lock]);
    } else {
        $owner->beginTransaction();
        $owner->table('costs')->where('id', $costId)->lockForUpdate()->first();
    }

    $processes = [];
    try {
        $script = <<<'PHP'
            Illuminate\Support\Facades\DB::statement("set application_name = 'receipt_attachment_test'");
            $actor = App\Domain\Actions\Actor::tradesman($argv[1], $argv[2]);
            $result = app(App\Domain\Actions\Actions::class)->run(
                $actor,
                new App\Domain\Costs\Actions\AttachCostReceipt($argv[3], $argv[4], 123450, 'CZK'),
            );
            echo $result->data['code'] ?? $result->outcome->value;
            PHP;
        foreach ($photos as $index => $file) {
            $processes[] = AppProcess::start($script, [$company->id, (string) $actor->id, $costs[$index], $file]);
        }
        $waiting = $sameFile ? "wait_event = 'advisory'" : "query like '%for update%'";
        AppProcess::waitUntil(
            fn (): bool => AppProcess::sessions('receipt_attachment_test', "wait_event_type = 'Lock' and {$waiting}") === 2,
            $processes,
            'Obě doložení musí čekat na příslušný zámek před zápisem.',
            seconds: null,
        );
    } finally {
        if ($sameFile) {
            $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$lock]);
        } else {
            $owner->rollBack();
        }
    }

    $outcomes = [];
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));
        $outcomes[] = trim($process->getOutput());
    }

    $stored = $owner->table('costs')->where('company_id', $company->id)->whereNotNull('file_id')->sole();
    $events = CompanyActions::events($company, 'cost.receipt_attached');
    expect($outcomes)->toEqualCanonicalizing(['ok', 'attachment_conflict'])
        ->and($stored->file_id)->toBeIn($photos)
        ->and($events)->toHaveCount(1)
        ->and($events[0]['aggregate_id'])->toBe($stored->id)
        ->and($events[0]['payload']['file_id'])->toBe($stored->file_id);
})->with(['jedna fotka ke dvěma nákladům' => [true], 'dvě fotky k jednomu nákladu' => [false]]);
