<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ReadReceipt\ReadReceiptTool;
use App\Domain\Assistant\Tools\ReadReceipt\ReceiptOutcomeText;
use App\Domain\Conversation\Kinds\FileUser\ConversationFiles;
use App\Domain\Costs\Receipts\ReceiptReader;
use App\Domain\Costs\Receipts\Receipts;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Files\ScanStatus;
use App\Domain\SpendingCap\Cap\SpendingCap;
use App\Domain\SpendingCap\Cap\SpendingCapState;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Conversations;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;

/*
 * Fotka účtenky z rozhovoru jako náklad (#504 B1) přes šev tahu s fake modelem: řemeslník pošle fotku, Bára
 * zavolá `read_receipt` s `file_id` ze vstupu, účtenku přečte druhé volání modelu a náklad se zapíše. Výsledek
 * pro model nese údaje z účtenky. Fotka v kontrole virů, fotka, kterou model neumí, a tvrdý strop útraty náklad
 * nezapíšou a model dostane radu. Co model z opravdové účtenky přečte, měří eval.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    Queue::fake([ScanFileObject::class]);
    $this->scene = Appointments::scene();
    Turns::drainEvents();

    // Řemeslník pošle fotku do rozhovoru; s `$clean` ji kontrola virů už pustila.
    $this->photo = function (string $bytes, bool $clean = true): string {
        $entry = (string) Str::uuid7();
        $sent = app(ConversationFiles::class)->append($this->scene->tradesman(), $entry, FileFixtures::stream($bytes), null);
        expect($sent->ok())->toBeTrue((string) $sent->reason);
        $file = $sent->data['file_id'] ?? CompanyContext::run($this->scene->company->id, fn () => DB::table('files')->orderByDesc('created_at')->value('id'));
        if ($clean) {
            app(Files::class)->recordScan(Actor::system($this->scene->company->id), (string) $file, ScanStatus::Clean);
        }

        return (string) $file;
    };

    // Řemeslník napíše větu, Bára zavolá `read_receipt` a účtenku přečte `$reading`; tah končí větou.
    $this->read = function (string $file, ?Reply $reading = null): FakeModel {
        $model = FakeModel::swap([
            Reply::withToolCall(ReadReceiptTool::NAME, ['file_id' => $file], id: 'call_receipt'),
            ...($reading === null ? [] : [$reading]),
            Reply::withText('Hotovo.'),
        ]);
        Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Zapiš tu účtenku.']);
        TradesmanTurns::run($this->scene);

        return $model;
    };

    $this->receipt = fn (array $fields = []): Reply => Reply::withText(json_encode([
        'is_receipt' => true, 'supplier' => 'Hornbach Brno', 'purchased_on' => '2026-11-20', 'total' => 123450,
        'currency' => 'CZK', 'vat_amount' => 21425, 'job' => 'overhead', 'job_id' => null, ...$fields,
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

    $this->costIds = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('costs')->pluck('id')->all());

    $this->costs = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('costs')->get(['file_id', 'job_id', 'total', 'origin'])->map(fn (object $row) => (array) $row)->all());
});

afterEach(fn () => Turns::repairInserts());

it('fotka z rozhovoru: Bára ji přečte, náklad se zapíše k zakázce a výsledek nese údaje z účtenky', function () {
    $file = ($this->photo)(FileFixtures::png('uctenka'));

    $model = ($this->read)($file, ($this->receipt)(['job' => 'job', 'job_id' => $this->scene->jobId]));

    expect(($this->costs)())->toBe([['file_id' => $file, 'job_id' => $this->scene->jobId, 'total' => 123450, 'origin' => 'receipt_photo']])
        ->and(array_column($model->prompts(), 'purpose'))->toContain(ReceiptReader::PURPOSE)
        ->and(ReplyTurns::results($model))->toBe([[sprintf(ReceiptOutcomeText::RECORDED, ($this->costIds)()[0], json_encode([
            'supplier' => 'Hornbach Brno', 'purchased_on' => '2026-11-20', 'total' => 123450, 'currency' => 'CZK', 'vat_amount' => 21425, 'job_id' => $this->scene->jobId,
        ], JSON_UNESCAPED_UNICODE)), false]]);
});

it('nejasné údaje zůstanou prázdné a Bára dostane, které to jsou', function () {
    $file = ($this->photo)(FileFixtures::png('nejasna'));

    $model = ($this->read)($file, ($this->receipt)(['total' => null, 'job' => 'unclear']));

    expect(ReplyTurns::results($model)[0][0])->toEndWith(sprintf(ReceiptOutcomeText::UNCLEAR, 'total, job'))
        ->and(array_column(($this->costs)(), 'total'))->toBe([null]);
});

it('táž fotka podruhé nový náklad nezaloží a model ji znovu nečte', function () {
    $file = ($this->photo)(FileFixtures::png('dvakrat'));
    ($this->read)($file, ($this->receipt)());

    $model = ($this->read)($file);

    expect(($this->costs)())->toHaveCount(1)
        ->and(array_column($model->prompts(), 'purpose'))->not->toContain(ReceiptReader::PURPOSE)
        ->and(ReplyTurns::results($model)[0][0])->toStartWith('K téhle fotce už náklad zapsaný je');
});

it('fotka v kontrole virů: model ji nedostane, náklad nevznikne a Bára řekne, že se ještě kontroluje', function () {
    $file = ($this->photo)(FileFixtures::png('sken'), clean: false);

    $model = ($this->read)($file);

    expect(($this->costs)())->toBe([])
        ->and(array_column($model->prompts(), 'purpose'))->not->toContain(ReceiptReader::PURPOSE)
        ->and(ReplyTurns::results($model)[0][0])->toStartWith('Fotka se ještě kontroluje na viry');
});

it('nad tvrdým stropem útraty se účtenka nečte a fotka zůstane na později', function () {
    $file = ($this->photo)(FileFixtures::png('strop'));
    app()->instance(SpendingCap::class, new class implements SpendingCap
    {
        public function state(string $companyId): SpendingCapState
        {
            return SpendingCapState::Hard;
        }
    });

    $model = ($this->read)($file);

    expect(($this->costs)())->toBe([])
        ->and(array_column($model->prompts(), 'purpose'))->not->toContain(ReceiptReader::PURPOSE)
        ->and(ReplyTurns::results($model))->toBe([[ReadReceiptTool::OVER_CAP, false]]);
});

it('neznámé, cizí nebo zavirované file_id je chyba nástroje a nic se nezapíše', function (Closure $file) {
    $model = ($this->read)($file->call($this));

    expect(($this->costs)())->toBe([])
        ->and(ReplyTurns::results($model))->toBe([[ReadReceiptTool::NOT_FOUND, true]]);
})->with([
    'není UUID' => fn () => 'uctenka.jpg',
    'neexistuje' => fn () => (string) Str::uuid7(),
    'zavirovaná' => function () {
        $file = ($this->photo)(FileFixtures::png('virus'), clean: false);
        app(Files::class)->recordScan(Actor::system($this->scene->company->id), $file, ScanStatus::Infected, 'Eicar-Test-Signature');

        return $file;
    },
]);

it('každý stav čtení účtenky má pro model větu, i HEIC a čtení za někoho, kdo náklady nezapisuje', function () {
    $statuses = array_values(array_filter((new ReflectionClass(Receipts::class))->getConstants(), is_string(...)));

    foreach ($statuses as $status) {
        $text = ReceiptOutcomeText::of(['status' => $status, 'unclear' => [], 'cost' => []])->text;
        expect($text)->not->toBe('');
    }
    expect(ReceiptOutcomeText::of(['status' => Receipts::UNSUPPORTED_IMAGE])->text)->toContain('HEIC');
});
