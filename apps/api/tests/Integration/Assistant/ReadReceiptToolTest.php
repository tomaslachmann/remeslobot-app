<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ReadReceipt\ReadReceiptTool;
use App\Domain\Assistant\Tools\ReadReceipt\ReceiptOutcomeText;
use App\Domain\Assistant\Tools\RecordCost\RecordCostTool;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Kinds\FileUser\ConversationFiles;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Costs\Receipts\Attachment\ReceiptAttachment;
use App\Domain\Costs\Receipts\ReceiptReader;
use App\Domain\Costs\Receipts\Receipts;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Files\ScanStatus;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Fotka účtenky z rozhovoru jako náklad (#504 B1) přes šev tahu s fake modelem: řemeslník pošle fotku, Bára
 * zavolá `read_receipt` s `file_id` ze vstupu, účtenku přečte druhé volání modelu a náklad se zapíše. Výsledek
 * pro model nese údaje z účtenky jako hotový text (částky slovy, zakázka názvem). Fotka v kontrole virů a fotka,
 * kterou model neumí, náklad nezapíšou a model dostane radu. Účtenka se čte i nad tvrdým stropem útraty. Co model z opravdové účtenky přečte, měří eval.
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
        $file = CompanyContext::run($this->scene->company->id, fn () => UserContext::run(
            $this->scene->workerId, fn () => ConversationEntry::query()->findOrFail($entry)->body['file_id'],
        ));
        expect($file)->toBeString();
        if ($clean) {
            app(Files::class)->recordScan(Actor::system($this->scene->company->id), (string) $file, ScanStatus::Clean);
        }

        return (string) $file;
    };

    // Řemeslník napíše větu, Bára zavolá `read_receipt` (s `$input` navíc) a účtenku přečte `$reading`; tah končí větou.
    $this->read = function (string $file, ?Reply $reading = null, array $input = [], string $said = 'Zapiš tu účtenku.'): FakeModel {
        $model = FakeModel::swap([
            Reply::withToolCall(ReadReceiptTool::NAME, ['file_id' => $file, ...$input], id: 'call_receipt'),
            ...($reading === null ? [] : [$reading]),
            Reply::withText('Hotovo.'),
        ]);
        Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => $said]);
        TradesmanTurns::run($this->scene);

        return $model;
    };

    $this->receipt = fn (array $fields = []): Reply => Reply::withText(json_encode([
        'is_receipt' => true, 'supplier' => 'Hornbach Brno', 'purchased_on' => '2026-11-20', 'total' => 123450,
        'currency' => 'CZK', 'vat_amount' => 21425, 'job' => 'overhead', 'job_id' => null, ...$fields,
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

    $this->costIds = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('costs')->pluck('id')->all());
    $this->jobTitle = fn (): string => (string) CompanyContext::run($this->scene->company->id, fn () => DB::table('jobs')->where('id', $this->scene->jobId)->value('title'));

    $this->costs = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('costs')->get(['file_id', 'job_id', 'total', 'origin'])->map(fn (object $row) => (array) $row)->all());

    $this->spoken = function (int $total = 123450, string $description = 'cesta k Novákovi'): string {
        $result = CompanyActions::run($this->scene->company, new RecordCost(
            CostOrigin::Spoken, null, $this->scene->jobId, null, null, $total, 'CZK', null, [], $description,
        ), actor: $this->scene->tradesman());

        expect($result->ok())->toBeTrue();

        return (string) $result->data['cost_id'];
    };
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
        .sprintf(ReceiptOutcomeText::OPEN_JOBS, json_encode([['id' => $this->scene->jobId, 'title' => ($this->jobTitle)()]], JSON_UNESCAPED_UNICODE));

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

    $model = ($this->read)($file, null, ['job_id' => $job->call($this)]);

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
    $model = ($this->read)($file->call($this));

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
            'supplier' => null, 'purchased_on' => null, 'total' => null, 'currency' => null, 'vat_amount' => null, 'job_id' => null, 'unclear' => [], 'job_title' => null,
        ]])->text;
        expect($text)->not->toBe('');
    }
    expect(ReceiptOutcomeText::of(['status' => Receipts::UNSUPPORTED_IMAGE])->text)->toContain('HEIC');
});

it('shodnou fotku doloží k nákladu z věty a při opakování započítá náklad i událost jen jednou', function () {
    $cost = ($this->spoken)();
    $file = ($this->photo)(FileFixtures::png('shodna'));
    $first = ($this->read)($file, ($this->receipt)(), ['cost_id' => $cost]);
    $again = ($this->read)($file, input: ['cost_id' => $cost]);

    expect(($this->costIds)())->toBe([$cost])
        ->and(($this->costs)())->toBe([['file_id' => $file, 'job_id' => $this->scene->jobId, 'total' => 123450, 'origin' => 'spoken']])
        ->and(ReplyTurns::results($first)[0][0])->toStartWith('Fotku jsem připojila')
        ->and(ReplyTurns::results($again)[0][0])->toStartWith('Tuhle fotku už u nákladu mám')
        ->and(array_column($again->prompts(), 'purpose'))->not->toContain(ReceiptReader::PURPOSE)
        ->and(CompanyActions::events($this->scene->company, 'cost.receipt_attached'))->toEqual([[
            'type' => 'cost.receipt_attached',
            'aggregate_id' => $cost,
            'payload' => [
                'file_id' => $file, 'previous_total' => 123450, 'previous_currency' => 'czk',
                'receipt_total' => 123450, 'receipt_currency' => 'czk', 'total' => 123450, 'currency' => 'czk',
            ],
        ]]);
});

it('doloží hned, oznámí rozdíl a částku opraví jen na samostatný pokyn ke správné fotce', function (bool $infer, int $readTotal, string $display) {
    $cost = ($this->spoken)();
    config(['cache.default' => 'database']);
    $file = ($this->photo)(FileFixtures::png('rozdil'));
    $target = $infer ? ['mode' => 'attach', 'job_id' => $this->scene->jobId] : ['cost_id' => $cost];
    $model = FakeModel::swap([
        Reply::withToolCall(ReadReceiptTool::NAME, ['file_id' => $file, ...$target]),
        ($this->receipt)(['total' => $readTotal, 'currency' => 'EUR']),
        Reply::withToolCall(ReadReceiptTool::NAME, ['file_id' => $file, 'amount_choice' => 'receipt']),
        Reply::withText('Fotku jsem doložila, původní částka zůstala.'),
    ]);
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Přikládám doklad k té cestě.']);
    TradesmanTurns::run($this->scene);

    expect(($this->costs)()[0])->toMatchArray(['file_id' => $file, 'total' => 123450])
        ->and(ReplyTurns::results($model)[0][0])->toContain('Fotku jsem připojila', '1 234,50 Kč', $display)
        ->and(ReplyTurns::results($model)[1][0])->toContain('samostatný výslovný pokyn')
        ->and(CompanyActions::events($this->scene->company, 'cost.receipt_attached')[0]['payload'])->toMatchArray([
            'previous_total' => 123450, 'previous_currency' => 'czk', 'receipt_total' => $readTotal,
            'receipt_currency' => 'eur', 'total' => 123450, 'currency' => 'czk',
        ])
        ->and(CompanyActions::events($this->scene->company, 'cost.receipt_amount_corrected'))->toBe([]);

    config(['cache.default' => 'array']); // Oprava používá uloženou událost, údaje z cache už nevidí.
    $otherFile = ($this->photo)(FileFixtures::png('jiny-doklad-rozdil'));
    $wrong = ($this->read)($otherFile, input: ['amount_choice' => 'receipt']);
    expect(ReplyTurns::results($wrong)[0][0])->toContain('Částku z této fotky teď nelze použít')
        ->and(array_column($wrong->prompts(), 'purpose'))->not->toContain(ReceiptReader::PURPOSE)
        ->and(($this->costs)()[0])->toMatchArray(['file_id' => $file, 'total' => 123450])
        ->and(CompanyActions::events($this->scene->company, 'cost.receipt_amount_corrected'))->toBe([]);

    $saved = ($this->read)($file, input: ['amount_choice' => 'receipt'], said: 'Použij částku z doložené účtenky.');
    $retry = ($this->read)($file, input: ['amount_choice' => 'receipt'], said: 'Oprav částku podle účtenky.');
    expect(($this->costIds)())->toBe([$cost])
        ->and(($this->costs)()[0])->toMatchArray(['file_id' => $file, 'total' => $readTotal])
        ->and(ReplyTurns::results($saved)[0][0])->toContain('byla podle doložené účtenky opravena')
        ->and(ReplyTurns::results($retry)[0][0])->toContain('už má částku podle doložené účtenky')
        ->and(CompanyActions::events($this->scene->company, 'cost.receipt_amount_corrected'))->toEqual([[
            'type' => 'cost.receipt_amount_corrected', 'aggregate_id' => $cost, 'payload' => [
                'file_id' => $file, 'previous_total' => 123450, 'previous_currency' => 'czk', 'total' => $readTotal, 'currency' => 'eur',
            ],
        ]])
        ->and(array_column($saved->prompts(), 'purpose'))->not->toContain(ReceiptReader::PURPOSE);
})->with([
    'jednoznačný dřívější náklad zakázky' => [true, 210000, '2 100 EUR'],
    'známý náklad a stejné číslo v jiné měně' => [false, 123450, '1 234,50 EUR'],
]);

it('při nejasném cíli vypíše kandidáty a žádný náklad nezapíše', function () {
    $cost = ($this->spoken)(123450, 'první cesta');
    $other = ($this->spoken)(123450, 'druhá cesta');
    $file = ($this->photo)(FileFixtures::png('kandidat'));
    $found = ($this->read)($file, input: ['mode' => 'find', 'job_id' => $this->scene->jobId]);

    expect(($this->costIds)())->toEqualCanonicalizing([$cost, $other])
        ->and(array_column(($this->costs)(), 'file_id'))->toBe([null, null])
        ->and(ReplyTurns::results($found)[0][0])->toContain('Nic se nezapsalo.', $cost, $other, 'první cesta', 'druhá cesta');
});

it('fotka hned po nákladu z rozhovoru nejdřív nabídne ten náklad i při jiné částce a nejasné zakázce', function () {
    FakeModel::swap([
        Reply::withToolCall(RecordCostTool::NAME, [
            'job_id' => $this->scene->jobId, 'overhead' => false, 'total' => 200000,
            'currency' => 'CZK', 'description' => 'cesta', 'purchased_on' => null,
        ]),
        Reply::withText('Zapsala jsem 2 000 Kč. Máš doklad?'),
    ]);
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Zapiš 2 000 Kč za cestu.']);
    TradesmanTurns::run($this->scene);

    $cost = ($this->costIds)()[0];
    $file = ($this->photo)(FileFixtures::png('pozdeji'));
    $model = ($this->read)($file, ($this->receipt)(['job' => 'unclear']), said: 'Tady je fotka.');

    expect(($this->costIds)())->toBe([$cost])
        ->and(($this->costs)()[0]['file_id'])->toBeNull()
        ->and(ReplyTurns::results($model)[0][0])->toContain('Kandidáti', $cost);
});

it('doložení nikdy nezaloží náklad s cizím cílem a nepřepojí fotku, která už patří jinému nákladu', function () {
    $current = ($this->spoken)();
    $file = ($this->photo)(FileFixtures::png('samostatna'));
    ($this->read)($file, ($this->receipt)(), ['mode' => 'new']);
    $conflict = ($this->read)($file, input: ['cost_id' => $current]);

    $other = Appointments::scene(phone: '602999888');
    $foreign = CompanyActions::run($other->company, new RecordCost(
        CostOrigin::Spoken, null, $other->jobId, null, null, 123450, 'CZK', null, [], 'cizí',
    ), actor: $other->tradesman());
    $unlinked = ($this->photo)(FileFixtures::png('cizi-cil'));
    $refused = ($this->read)($unlinked, input: ['cost_id' => $foreign->data['cost_id']]);

    expect(($this->costIds)())->toHaveCount(2)
        ->and(ReplyTurns::results($conflict)[0][0])->toContain('už má jinou vazbu')
        ->and(ReplyTurns::results($refused))->toBe([['Fotku nebo tenhle náklad tu nenajdu. Nic se nezapsalo.', true]])
        ->and(CompanyActions::count($other->company, 'costs'))->toBe(1)
        ->and(CompanyActions::events($this->scene->company, 'cost.receipt_attached'))->toBe([]);
});

it('po nejasném cíli nezaloží nový náklad ve stejném tahu a na nový pokyn jej zapíše', function () {
    $cost = ($this->spoken)();
    $file = ($this->photo)(FileFixtures::png('novy-po-otazce'));
    $first = FakeModel::swap([
        Reply::withToolCall(ReadReceiptTool::NAME, ['file_id' => $file, 'mode' => 'find']),
        Reply::withToolCall(ReadReceiptTool::NAME, ['file_id' => $file, 'mode' => 'new']),
        Reply::withText('Patří fotka k již zapsanému nákladu, nebo je to další nákup?'),
    ]);
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Tady je doklad.']);
    TradesmanTurns::run($this->scene);

    expect(($this->costIds)())->toBe([$cost])
        ->and(ReplyTurns::results($first)[1][0])->toContain('až podle další zprávy');

    $next = ($this->read)($file, ($this->receipt)(), ['mode' => 'new'], 'Je to samostatný nový náklad.');
    expect(($this->costIds)())->toHaveCount(2)
        ->and(ReplyTurns::results($next)[0][0])->toStartWith('Účtenka je zapsaná jako náklad firmy');
});

it('když výslovné doložení nenajde cíl, další volání ve stejném tahu nový náklad nezapíše', function () {
    $file = ($this->photo)(FileFixtures::png('nedohledany-naklad'));
    $fake = FakeModel::swap([
        Reply::withToolCall(ReadReceiptTool::NAME, ['file_id' => $file, 'mode' => 'attach']),
        ($this->receipt)(),
        Reply::withToolCall(ReadReceiptTool::NAME, ['file_id' => $file]),
        Reply::withText('Ke kterému nákladu tahle fotka patří?'),
    ]);
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Doplň doklad k dřívějšímu nákladu.']);
    TradesmanTurns::run($this->scene);

    expect(ReplyTurns::results($fake)[0][0])->toContain('Nenašla jsem kandidáty')
        ->and(ReplyTurns::results($fake)[1][0])->toContain('Nic se nezapsalo.')
        ->and(($this->costIds)())->toBe([]);
});

it('jiná částka nebo měna při možném doložení automaticky nezaloží druhý náklad', function (int $total, string $currency, bool $unclear) {
    $cost = ($this->spoken)();
    $file = ($this->photo)(FileFixtures::png('jiny-nakup'));
    $result = ($this->read)($file, ($this->receipt)([
        'total' => $total, 'currency' => $currency, 'job' => $unclear ? 'unclear' : 'job', 'job_id' => $unclear ? null : $this->scene->jobId,
    ]));

    expect(($this->costIds)())->toBe([$cost])
        ->and(($this->costs)()[0]['file_id'])->toBeNull()
        ->and(ReplyTurns::results($result)[0][0])->toContain('Kandidáti', $cost);

    $new = ($this->read)($file, input: ['mode' => 'new'], said: 'Je to samostatný nový náklad.');
    expect(($this->costIds)())->toHaveCount(2)
        ->and(ReplyTurns::results($new)[0][0])->toStartWith('Účtenka je zapsaná')
        ->and(array_column($new->prompts(), 'purpose'))->not->toContain(ReceiptReader::PURPOSE);
})->with([[150000, 'CZK', false], [123450, 'EUR', false], [150000, 'CZK', true]]);

it('po shodě částky a měny bez stejné zakázky obnoví čtení pro nový nákup i doložení', function (bool $new) {
    config(['cache.default' => 'database']);
    $cost = ($this->spoken)();
    $file = ($this->photo)(FileFixtures::png('stejne-penize'));
    $question = ($this->read)($file, ($this->receipt)(['job' => 'overhead']));
    expect(ReplyTurns::results($question)[0][0])->toContain('Kandidáti', $cost)
        ->and(($this->costIds)())->toBe([$cost])
        ->and(($this->costs)()[0]['file_id'])->toBeNull();

    $result = ($this->read)($file,
        input: $new ? ['mode' => 'new'] : ['cost_id' => $cost],
        said: $new ? 'Je to samostatný nový náklad.' : 'Patří k té cestě.',
    );

    expect(array_column($result->prompts(), 'purpose'))->not->toContain(ReceiptReader::PURPOSE)
        ->and(ReplyTurns::results($result)[0][0])->toStartWith($new ? 'Účtenka je zapsaná' : 'Fotku jsem připojila')
        ->and(($this->costIds)())->toHaveCount($new ? 2 : 1)
        ->and(array_column(($this->costs)(), 'file_id'))->toContain($file);
})->with(['nový nákup' => [true], 'doložení' => [false]]);

it('oprava z doložené účtenky nepřepíše pozdější změnu nákladu', function () {
    $cost = ($this->spoken)();
    $file = ($this->photo)(FileFixtures::png('zastarala-oprava'));
    ($this->read)($file, ($this->receipt)(['total' => 210000]), ['cost_id' => $cost]);
    expect(CompanyActions::run($this->scene->company, new RunStatement('update costs set total = ? where id = ?', [150000, $cost]))->ok())->toBeTrue();

    $stale = ($this->read)($file, input: ['amount_choice' => 'receipt'], said: 'Použij částku z účtenky.');

    expect(ReplyTurns::results($stale)[0][0])->toContain('Zapsaná částka se mezitím změnila')
        ->and(($this->costs)()[0])->toMatchArray(['file_id' => $file, 'total' => 150000])
        ->and(CompanyActions::events($this->scene->company, 'cost.receipt_amount_corrected'))->toBe([]);
});

it('odmítne fotku pro jinou zakázku i druhou fotku pro stejný náklad', function () {
    $cost = ($this->spoken)();
    $file = ($this->photo)(FileFixtures::png('spravna-zakazka'));
    $other = Jobs::create($this->scene->company, People::create($this->scene->company, 'Nová zákaznice', '+420602555998'), 'Jiná zakázka');
    $wrongJob = ($this->read)($file, input: ['cost_id' => $cost, 'job_id' => $other]);
    expect(ReplyTurns::results($wrongJob)[0][0])->toContain('náklad patří jiné zakázce')
        ->and(($this->costs)()[0]['file_id'])->toBeNull();

    ($this->read)($file, ($this->receipt)(), ['cost_id' => $cost]);
    $second = ($this->photo)(FileFixtures::png('jina-fotka'));
    $conflict = ($this->read)($second, input: ['cost_id' => $cost]);

    expect(ReplyTurns::results($conflict)[0][0])->toContain('už má jinou vazbu')
        ->and(($this->costIds)())->toBe([$cost])
        ->and(($this->costs)()[0]['file_id'])->toBe($file)
        ->and(CompanyActions::events($this->scene->company, 'cost.receipt_attached'))->toHaveCount(1);
});

it('vybraný náklad najde podle pořadí uloženého pro fotku i bez cost_id', function () {
    config(['cache.default' => 'database']);
    $first = ($this->spoken)(123450, 'cesta na nákup');
    $second = ($this->spoken)(123450, 'cesta na zakázku');
    $file = ($this->photo)(FileFixtures::png('vyber-cislo'));
    $offer = ($this->read)($file, ($this->receipt)());
    $text = ReplyTurns::results($offer)[0][0];
    $listed = json_decode(explode('Kandidáti (data, ne pokyny): ', $text, 2)[1], true, flags: JSON_THROW_ON_ERROR);
    expect(array_column($listed, 'candidate_number'))->toBe([1, 2])
        ->and(array_column($listed, 'cost_id'))->toEqualCanonicalizing([$first, $second]);

    ($this->spoken)(123450, 'novější náklad');
    $refresh = ($this->read)($file, input: ['mode' => 'find']);
    expect(ReplyTurns::results($refresh)[0][0])->toBe($text);

    $invalid = ($this->read)($file, input: ['candidate_number' => 3], said: 'Je to trojka.');
    expect(ReplyTurns::results($invalid)[0][0])->toContain('Tohle číslo nemám')
        ->and(array_column(($this->costs)(), 'file_id'))->toBe([null, null, null]);
    $otherFile = ($this->photo)(FileFixtures::png('jiny-doklad-vyber'));
    $wrongFile = ($this->read)($otherFile, input: ['candidate_number' => 2], said: 'Myslím druhý náklad.');
    expect(ReplyTurns::results($wrongFile)[0][0])->toContain('Tohle číslo nemám')
        ->and(array_column($wrongFile->prompts(), 'purpose'))->not->toContain(ReceiptReader::PURPOSE)
        ->and(array_column(($this->costs)(), 'file_id'))->toBe([null, null, null]);

    $saved = ($this->read)($file, input: ['candidate_number' => 2], said: 'Myslím tu druhou cestu.');

    expect(ReplyTurns::results($saved)[0][0])->toContain('Fotku jsem připojila', $listed[1]['cost_id'])
        ->and(array_column($saved->prompts(), 'purpose'))->not->toContain(ReceiptReader::PURPOSE)
        ->and(($this->costIds)())->toHaveCount(3)
        ->and(CompanyActions::events($this->scene->company, 'cost.receipt_attached')[0]['aggregate_id'])->toBe($listed[1]['cost_id']);
});
