<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Tools\ReadReceipt\ReadReceiptTool;
use App\Domain\Assistant\Tools\ReadReceipt\ReceiptOutcomeText;
use App\Domain\Conversation\Kinds\FileUser\ConversationFiles;
use App\Domain\Costs\Receipts\Attachment\ReceiptAttachment;
use App\Domain\Costs\Receipts\ReceiptReader;
use App\Domain\Costs\Receipts\Receipts;
use App\Domain\Files\Files;
use App\Domain\Files\ScanStatus;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReceiptTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Files\FileFixtures;

/*
 * Fotka účtenky z rozhovoru jako náklad (#504 B1) přes šev tahu s fake modelem: řemeslník pošle fotku, Bára
 * zavolá `read_receipt` s `file_id` ze vstupu, účtenku přečte druhé volání modelu a náklad se zapíše. Výsledek
 * pro model nese údaje z účtenky jako hotový text (částky slovy, zakázka názvem). Fotka v kontrole virů a fotka,
 * kterou model neumí, náklad nezapíšou a model dostane radu. Účtenka se čte i nad tvrdým stropem útraty. Co model z opravdové účtenky přečte, měří eval.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $turns = ReceiptTurns::install();
    $this->scene = $turns->scene;
    $this->photo = $turns->photo(...);
    $this->read = $turns->read(...);
    $this->receipt = $turns->receipt(...);
    $this->costIds = $turns->costIds(...);
    $this->costs = $turns->costs(...);
    $this->jobTitle = $turns->jobTitle(...);
});

afterEach(fn () => Turns::repairInserts());

it('fotka z rozhovoru: Bára ji přečte, náklad se zapíše k zakázce a výsledek nese údaje z účtenky', function () {
    $file = ($this->photo)(FileFixtures::png('uctenka'));

    $model = ($this->read)($file, ($this->receipt)(['job' => 'job', 'job_id' => $this->scene->jobId]));

    expect(($this->costs)())->toBe([['file_id' => $file, 'job_id' => $this->scene->jobId, 'total' => 123450, 'origin' => 'receipt_photo']])
        ->and(array_column($model->prompts(), 'purpose'))->toContain(ReceiptReader::PURPOSE)
        ->and(ReplyTurns::results($model))->toBe([[sprintf(ReceiptOutcomeText::RECORDED, ($this->costIds)()[0], json_encode([
            'supplier' => 'Hornbach Brno', 'purchased_on' => '2026-11-20', 'total' => '1 234,50 Kč', 'vat' => '214,25 Kč',
            'job' => ['id' => $this->scene->jobId, 'title' => ($this->jobTitle)()],
        ], JSON_UNESCAPED_UNICODE)), false]]);
});

it('účtenka bez zakázky je režie a Bára to dostane slovy, ne jako prázdnou zakázku', function () {
    $file = ($this->photo)(FileFixtures::png('rezie'));

    $model = ($this->read)($file, ($this->receipt)(['currency' => 'EUR', 'total' => 4599, 'vat_amount' => null]));

    expect(ReplyTurns::results($model)[0][0])->toContain('"total":"45,99 EUR","vat":null,"job":"'.ReceiptOutcomeText::OVERHEAD.'"');
});

it('nejasné údaje zůstanou prázdné, Bára dostane, které to jsou, a k zakázce otevřené zakázky; i při dalším čtení', function () {
    $file = ($this->photo)(FileFixtures::png('nejasna'));
    $tail = sprintf(ReceiptOutcomeText::UNCLEAR, 'total, job')
        .sprintf(ReceiptOutcomeText::OPEN_JOBS, json_encode([['id' => $this->scene->jobId, 'title' => ($this->jobTitle)(), 'customer_name' => null]], JSON_UNESCAPED_UNICODE));

    $model = ($this->read)($file, ($this->receipt)(['total' => null, 'job' => 'unclear']));
    $again = ($this->read)($file);

    expect(ReplyTurns::results($model)[0][0])->toEndWith($tail)
        ->and(ReplyTurns::results($model)[0][0])->toContain('"total":null,"vat":"214,25 Kč","job":null')
        ->and(ReplyTurns::results($again)[0][0])->toStartWith(sprintf(ReceiptOutcomeText::EXISTS, ($this->costIds)()[0], ''))
        ->and(ReplyTurns::results($again)[0][0])->toEndWith($tail)
        ->and(array_column(($this->costs)(), 'total'))->toBe([null]);
});

it('zakázka, kterou řemeslník řekl, přebije přiřazení modelu a nejasná už není', function () {
    $file = ($this->photo)(FileFixtures::png('zakazka'));

    $model = ($this->read)($file, ($this->receipt)(['job' => 'unclear']), ['job_id' => strtoupper($this->scene->jobId)]);

    expect(($this->costs)())->toBe([['file_id' => $file, 'job_id' => $this->scene->jobId, 'total' => 123450, 'origin' => 'receipt_photo']])
        ->and(ReplyTurns::results($model)[0][0])->toContain('"job":{"id":"'.$this->scene->jobId.'"')
        ->and(ReplyTurns::results($model)[0][0])->not->toContain('nepřečetla');
});

it('zakázku, kterou ve firmě nenajde, nástroj odmítne a účtenku nečte', function (Closure $job) {
    $file = ($this->photo)(FileFixtures::png('spatna-zakazka'));

    $id = $job->call($this);
    BlindFake::knows($id, 'test chyby: id, které ve firmě není nebo model nemá odkud znát; nástroj ho má odmítnout');

    $model = ($this->read)($file, null, ['job_id' => $id]);

    expect(($this->costs)())->toBe([])
        ->and(array_column($model->prompts(), 'purpose'))->not->toContain(ReceiptReader::PURPOSE)
        ->and(ReplyTurns::results($model))->toBe([[ReadReceiptTool::NO_JOB, true]]);
})->with([
    'není UUID' => fn () => 'koupelna',
    'neexistuje' => fn () => (string) Str::uuid7(),
    'zakázka jiné firmy' => fn () => Appointments::scene(phone: '602999777')->jobId,
]);

it('táž fotka podruhé nový náklad nezaloží, model ji znovu nečte a Bára dostane zapsané údaje', function () {
    $file = ($this->photo)(FileFixtures::png('dvakrat'));
    $first = ReplyTurns::results(($this->read)($file, ($this->receipt)(['job' => 'job', 'job_id' => $this->scene->jobId])))[0][0];

    $model = ($this->read)($file);

    expect(($this->costs)())->toHaveCount(1)
        ->and(array_column($model->prompts(), 'purpose'))->not->toContain(ReceiptReader::PURPOSE)
        ->and(ReplyTurns::results($model))->toBe([[sprintf(ReceiptOutcomeText::EXISTS, ($this->costIds)()[0], substr($first, (int) strpos($first, '{"supplier"'))), false]]);
});

it('job_id u už zapsané účtenky zakázku nezmění a Bára dostane, že se nezměnila; tatáž zakázka nic neříká', function (array $reading, bool $same, ?string $kept) {
    $file = ($this->photo)(FileFixtures::png('zapsana'));
    ($this->read)($file, ($this->receipt)([...$reading, 'job_id' => $reading['job'] === 'job' ? $this->scene->jobId : null]));
    $before = ($this->costs)();
    $sent = $same ? $this->scene->jobId : $this->scene->otherCustomer()->jobId;
    BlindFake::knows($sent, 'jiná zakázka firmy, kterou řemeslník řekl; Bára ji má z hledání, test ten krok vynechává');

    $text = ReplyTurns::results(($this->read)($file, null, ['job_id' => $sent]))[0][0];

    $sentences = array_values(array_filter([ReceiptOutcomeText::JOB_KEPT, ReceiptOutcomeText::JOB_KEPT_UNCLEAR], fn (string $sentence) => str_contains($text, $sentence)));

    expect(($this->costs)())->toBe($before)
        ->and($sentences)->toBe($kept === null ? [] : [$kept]);
})->with([
    'nejasná zakázka: pošle ji přes clarify_cost' => [['job' => 'unclear'], false, ReceiptOutcomeText::JOB_KEPT_UNCLEAR],
    'jistá zakázka: přeřadit zatím nejde' => [['job' => 'job'], false, ReceiptOutcomeText::JOB_KEPT],
    'režie: přeřadit zatím nejde' => [['job' => 'overhead'], false, ReceiptOutcomeText::JOB_KEPT],
    'stejná zakázka: nic se nemění a výsledek o tom nemluví' => [['job' => 'job'], true, null],
]);

it('fotka v kontrole virů: model ji nedostane, náklad nevznikne a Bára řekne, že se ještě kontroluje', function () {
    $file = ($this->photo)(FileFixtures::png('sken'), clean: false);

    $model = ($this->read)($file);

    expect(($this->costs)())->toBe([])
        ->and(array_column($model->prompts(), 'purpose'))->not->toContain(ReceiptReader::PURPOSE)
        ->and(ReplyTurns::results($model)[0][0])->toStartWith('Fotka se ještě kontroluje na viry');
});

it('neznámé, cizí nebo zavirované file_id je chyba nástroje a nic se nezapíše', function (Closure $file) {
    $id = $file->call($this);
    BlindFake::knows($id, 'test chyby: fotka, která v rozhovoru firmy není nebo neprošla kontrolou virů');
    $model = ($this->read)($id);

    expect(($this->costs)())->toBe([])
        ->and(ReplyTurns::results($model))->toBe([[ReadReceiptTool::NOT_FOUND, true]]);
})->with([
    'není UUID' => fn () => 'uctenka.jpg',
    'neexistuje' => fn () => (string) Str::uuid7(),
    'fotka jiné firmy' => function () {
        $other = Appointments::scene(phone: '602999888');
        app(ConversationFiles::class)->append($other->tradesman(), (string) Str::uuid7(), FileFixtures::stream(FileFixtures::png('cizi')), null);
        $file = (string) CompanyContext::run($other->company->id, fn () => DB::table('files')->value('id'));
        app(Files::class)->recordScan(Actor::system($other->company->id), $file, ScanStatus::Clean);

        return $file;
    },
    'zavirovaná' => function () {
        $file = ($this->photo)(FileFixtures::png('virus'), clean: false);
        app(Files::class)->recordScan(Actor::system($this->scene->company->id), $file, ScanStatus::Infected, 'Eicar-Test-Signature');

        return $file;
    },
]);

it('každý stav čtení účtenky má pro model větu, i HEIC a čtení za někoho, kdo náklady nezapisuje', function () {
    $statuses = array_values(array_filter((new ReflectionClass(Receipts::class))->getConstants(), is_string(...)));

    foreach ($statuses as $status) {
        $text = ReceiptOutcomeText::of(['status' => $status, 'comparison' => new ReceiptAttachment(123450, 'CZK', 210000, 'CZK'), 'unclear' => [], 'cost' => [
            'supplier' => null, 'description' => null, 'purchased_on' => null, 'total' => null, 'currency' => null, 'vat_amount' => null, 'job_id' => null, 'unclear' => [], 'job_title' => null,
        ]])->text;
        expect($text)->not->toBe('');
    }
    expect(ReceiptOutcomeText::of(['status' => Receipts::UNSUPPORTED_IMAGE])->text)->toContain('HEIC');
});

it('popis nástroje vede k prvnímu čtení jen s file_id; volby attach a new přicházejí až za ním (#1699)', function () {
    $definition = app(ReadReceiptTool::class)->definition();
    $description = $definition->description;
    $schema = json_decode($definition->parametersSchema, true, flags: JSON_THROW_ON_ERROR);

    expect(mb_strpos($description, 'jen s file_id'))->toBeInt()
        ->and(mb_strpos($description, 'jen s file_id'))->toBeLessThan(mb_strpos($description, 'mode attach'))
        ->and(mb_strpos($description, 'mode attach'))->toBeLessThan(mb_strpos($description, 'mode new'))
        ->and($description)->toContain('podle výsledku čtení')
        ->and($schema['required'])->toBe(['file_id'])
        ->and($schema['properties']['mode']['description'])->toContain('při prvním čtení');
});
