<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Costs\Actions\AttachCostReceipt;
use App\Domain\Costs\Actions\CorrectCostFromReceipt;
use App\Domain\Costs\Actions\DetachCostReceipt;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\AppProcess;
use Tests\Support\Assistant\ReceiptTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Akce nad doloženou fotkou (#1461) přes šev 1: přepsání částky podle účtenky ({@see CorrectCostFromReceipt}) a
 * odpojení fotky ({@see DetachCostReceipt}). Hlídá se, čí náklad a zakázku akce změní, že nepřebije souběžnou
 * změnu a že po odpojení nezůstane částka z cizího dokladu. Cestu přes nástroj hlídá `ReceiptAttachmentToolTest`.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->turns = ReceiptTurns::install();
    $this->scene = $this->turns->scene;
    $this->run = fn (Action $action, ?string $key = null): Result => CompanyActions::run($this->scene->company, $action, $key, $this->scene->tradesman());
    // Fotka s částkou `$receipt` doložená zprávou `$inputId` k nákladu `$cost`.
    $this->attach = function (string $cost, int $receipt, string $name, ?string $inputId = null) {
        $file = $this->turns->photo(FileFixtures::png($name));
        $row = ($this->row)($cost);
        $attached = ($this->run)(
            new AttachCostReceipt($cost, $file, $receipt, 'CZK', $row['total'], $row['currency']),
            AttachCostReceipt::key($inputId ?? (string) Str::uuid7(), $file, $cost),
        );
        expect($attached->ok())->toBeTrue((string) $attached->reason);

        return $file;
    };
    $this->row = fn (string $cost): array => (array) CompanyContext::run($this->scene->company->id, fn () => DB::table('costs')->where('id', $cost)->first(['file_id', 'total', 'currency']));
    $this->events = fn (string $name): array => array_column(CompanyActions::events($this->scene->company, "cost.receipt_{$name}"), 'payload');
});

afterEach(fn () => Turns::repairInserts());

it('přepsání odmítne jiný náklad nebo zakázku, než u kterých fotka je, i pokyn z téže zprávy jako doložení', function () {
    $cost = $this->turns->spoken(200000, 'cesta');
    $other = $this->turns->spoken(200000, 'materiál');
    $otherJob = Jobs::create($this->scene->company, People::create($this->scene->company, 'Nová zákaznice', '+420602555998'), 'Jiná zakázka');
    $attachedBy = (string) Str::uuid7();
    $file = ($this->attach)($cost, 210000, 'doklad', $attachedBy);
    $next = (string) Str::uuid7();

    $refused = array_map(fn (CorrectCostFromReceipt $action): ?string => ($this->run)($action)->data['code'] ?? null, [
        'jiný náklad' => new CorrectCostFromReceipt($file, $next, $other),
        'jiná zakázka' => new CorrectCostFromReceipt($file, $next, $cost, $otherJob),
        'zpráva doložení' => new CorrectCostFromReceipt($file, $attachedBy),
        'volná fotka' => new CorrectCostFromReceipt($this->turns->photo(FileFixtures::png('volna')), $next, $cost),
    ]);

    expect($refused)->toBe([
        'jiný náklad' => 'receipt_correction_unavailable', 'jiná zakázka' => 'receipt_correction_unavailable',
        'zpráva doložení' => 'instruction_required', 'volná fotka' => 'receipt_correction_unavailable',
    ])
        ->and(($this->row)($cost))->toBe(['file_id' => $file, 'total' => 200000, 'currency' => 'CZK'])
        ->and(($this->row)($other))->toBe(['file_id' => null, 'total' => 200000, 'currency' => 'CZK'])
        ->and(($this->events)('amount_corrected'))->toBe([]);

    $saved = ($this->run)(new CorrectCostFromReceipt($file, $next, $cost, $this->scene->jobId));

    expect($saved->data)->toMatchArray(['cost_id' => $cost, 'already_corrected' => false, 'previous_total' => 200000, 'previous_currency' => 'CZK'])
        ->and(($this->row)($cost))->toBe(['file_id' => $file, 'total' => 210000, 'currency' => 'CZK'])
        ->and(($this->events)('amount_corrected'))->toHaveCount(1);
});

it('přepsání nepřebije náklad, kterému se od doložení změnila částka nebo jen měna', function (string $column, int|string $value) {
    $cost = $this->turns->spoken(200000, 'cesta');
    $file = ($this->attach)($cost, 210000, 'zmena');
    expect(($this->run)(new RunStatement("update costs set {$column} = ? where id = ?", [$value, $cost]))->ok())->toBeTrue();
    $before = ($this->row)($cost);

    $stale = ($this->run)(new CorrectCostFromReceipt($file, (string) Str::uuid7()));

    expect($stale->data['code'] ?? null)->toBe('amount_changed')
        ->and(($this->row)($cost))->toBe($before)
        ->and(($this->events)('amount_corrected'))->toBe([]);
})->with(['částka' => ['total', 150000], 'jen měna' => ['currency', 'EUR']]);

it('odpojení vrátí jen částku, kterou přepsala tatáž fotka, a stará fotka pak už částku nepřepíše', function () {
    $cost = $this->turns->spoken(200000, 'cesta');
    $first = ($this->attach)($cost, 210000, 'prvni');
    expect(($this->run)(new CorrectCostFromReceipt($first, (string) Str::uuid7()))->ok())->toBeTrue()
        ->and(($this->row)($cost)['total'])->toBe(210000);

    $detached = ($this->run)(new DetachCostReceipt($first));
    expect($detached->data)->toBe(['cost_id' => $cost, 'amount_restored' => true])
        ->and(($this->row)($cost))->toBe(['file_id' => null, 'total' => 200000, 'currency' => 'CZK']);

    // Jiná fotka u téhož nákladu: přepsání bere její částku, odpojená fotka už nic nezmůže.
    $second = ($this->attach)($cost, 190000, 'druha');
    $old = ($this->run)(new CorrectCostFromReceipt($first, (string) Str::uuid7(), $cost));
    expect($old->data['code'] ?? null)->toBe('receipt_correction_unavailable')
        ->and(($this->row)($cost))->toBe(['file_id' => $second, 'total' => 200000, 'currency' => 'CZK']);

    // Bez přepsání se částka při odpojení nemění, i když náklad nese starší opravu podle jiné fotky.
    $plain = ($this->run)(new DetachCostReceipt($second));
    $again = ($this->run)(new DetachCostReceipt($second));

    expect($plain->data)->toBe(['cost_id' => $cost, 'amount_restored' => false])
        ->and($again->data['code'] ?? null)->toBe('not_attached')
        ->and(($this->row)($cost))->toBe(['file_id' => null, 'total' => 200000, 'currency' => 'CZK'])
        ->and(($this->events)('detached'))->toEqual([
            ['file_id' => $first, 'previous_total' => 210000, 'previous_currency' => 'czk', 'total' => 200000, 'currency' => 'czk'],
            ['file_id' => $second, 'previous_total' => 200000, 'previous_currency' => 'czk', 'total' => 200000, 'currency' => 'czk'],
        ]);
});

it('odpojit nejde volnou fotku, samostatnou účtenku, fotku jiné firmy ani za člena', function () {
    $cost = $this->turns->spoken(200000, 'cesta');
    $attached = ($this->attach)($cost, 200000, 'dolozena');
    $free = $this->turns->photo(FileFixtures::png('volna'));
    $receipt = $this->turns->photo(FileFixtures::png('uctenka'));
    expect(($this->run)(new RecordCost(CostOrigin::ReceiptPhoto, $receipt, null, 'Hornbach', '2026-11-20', 90000, 'CZK', null, []))->ok())->toBeTrue();
    $member = Companies::user();
    Companies::addMember($this->scene->company, $member, 'member');

    $other = Appointments::scene(phone: '602999888');
    $foreign = CompanyActions::run($other->company, new DetachCostReceipt($attached), actor: $other->tradesman());
    $byMember = CompanyActions::run($this->scene->company, new DetachCostReceipt($attached), actor: Actor::tradesman($this->scene->company->id, $member->id));

    expect(($this->run)(new DetachCostReceipt($free))->data['code'] ?? null)->toBe('not_attached')
        ->and(($this->run)(new DetachCostReceipt($receipt))->data['code'] ?? null)->toBe('not_attached')
        ->and($foreign->data['code'] ?? null)->toBe('not_attached')
        ->and($byMember->ok())->toBeFalse()
        ->and(($this->row)($cost)['file_id'])->toBe($attached)
        ->and(CompanyActions::count($this->scene->company, 'costs'))->toBe(2)
        ->and(($this->events)('detached'))->toBe([]);
});

it('přepsání i odpojení čekají na zámek fotky a souběžná dvojice změní náklad jednou', function (string $action, string $event, array $outcomes) {
    $cost = $this->turns->spoken(200000, 'cesta');
    $file = ($this->attach)($cost, 210000, 'soubeh');
    $owner = DB::connection(Connections::OWNER);
    $lock = TransactionLock::key('cost_file', "{$this->scene->company->id}:{$file}");
    $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$lock]);

    try {
        $processes = [receiptActionProcess($this->scene, $action, $file), receiptActionProcess($this->scene, $action, $file)];
        AppProcess::waitUntil(
            fn (): bool => AppProcess::sessions('receipt_action_test', "wait_event_type = 'Lock' and wait_event = 'advisory'") === 2,
            $processes,
            'Obě akce musí před čtením nákladu čekat na zámek fotky.',
            seconds: null,
        );
    } finally {
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$lock]);
    }

    expect(receiptActionOutcomes($processes))->toEqualCanonicalizing($outcomes)
        ->and(($this->events)($event))->toHaveCount(1);
})->with([
    'přepsání' => ['correct', 'amount_corrected', ['corrected', 'already_corrected']],
    'odpojení' => ['detach', 'detached', ['detached', 'not_attached']],
]);

it('přepsání i odpojení čtou náklad pod zámkem řádku a nepřebijí změnu, která ho mezitím držela', function (string $action, array $after) {
    $cost = $this->turns->spoken(200000, 'cesta');
    $file = ($this->attach)($cost, 210000, 'radek');
    if ($action === 'detach') {
        expect(($this->run)(new CorrectCostFromReceipt($file, (string) Str::uuid7()))->ok())->toBeTrue();
    }
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();

    try {
        $owner->table('costs')->where('id', $cost)->lockForUpdate()->first();
        $process = receiptActionProcess($this->scene, $action, $file);
        AppProcess::waitUntil(
            fn (): bool => AppProcess::sessions('receipt_action_test', "wait_event_type = 'Lock' and query like '%for update%'") === 1,
            [$process],
            'Akce musí před rozhodnutím čekat na zámek řádku nákladu.',
            seconds: null,
        );
        $owner->table('costs')->where('id', $cost)->update(['total' => 150000]);
        $owner->commit();
    } catch (Throwable $e) {
        $owner->rollBack();

        throw $e;
    }

    expect(receiptActionOutcomes([$process]))->toBe([$after['outcome']])
        ->and(($this->row)($cost))->toBe(['file_id' => $after['file'] ? $file : null, 'total' => 150000, 'currency' => 'CZK']);
})->with([
    'přepsání vidí změněnou částku a nic nepřepíše' => ['correct', ['outcome' => 'amount_changed', 'file' => true]],
    'odpojení nevrátí částku, která už není z účtenky' => ['detach', ['outcome' => 'detached', 'file' => false]],
]);

/** Akce nad fotkou v samostatném procesu; vypíše, jak dopadla. */
function receiptActionProcess(Appointments $scene, string $action, string $file): Process
{
    $script = <<<'PHP'
        Illuminate\Support\Facades\DB::statement("set application_name = 'receipt_action_test'");
        $action = $argv[3] === 'detach'
            ? new App\Domain\Costs\Actions\DetachCostReceipt($argv[4])
            : new App\Domain\Costs\Actions\CorrectCostFromReceipt($argv[4], $argv[5]);
        $result = app(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::tradesman($argv[1], $argv[2]), $action);
        echo $result->data['code'] ?? match (true) {
            $argv[3] === 'detach' => 'detached',
            $result->data['already_corrected'] => 'already_corrected',
            default => 'corrected',
        };
        PHP;

    return AppProcess::start($script, [$scene->company->id, $scene->workerId, $action, $file, (string) Str::uuid7()]);
}

/**
 * @param  list<Process>  $processes
 * @return list<string>
 */
function receiptActionOutcomes(array $processes): array
{
    return array_map(function (Process $process): string {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));

        return trim($process->getOutput());
    }, $processes);
}
