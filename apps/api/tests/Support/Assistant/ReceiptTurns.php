<?php

namespace Tests\Support\Assistant;

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ReadReceipt\ReadReceiptTool;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Kinds\FileUser\ConversationFiles;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Costs\Receipts\ReceiptReader;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Files\ScanStatus;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;

/**
 * Scéna testů `read_receipt` přes šev tahu s fake modelem: řemeslník pošle fotku do rozhovoru, Bára zavolá
 * nástroj a účtenku přečte druhé volání modelu. Sdílí ji čtení účtenky (#504) i doložení k nákladu z věty (#1461).
 */
final readonly class ReceiptTurns
{
    private function __construct(public Appointments $scene) {}

    public static function install(): self
    {
        TradesmanTurns::install();
        app()->instance(ObjectStore::class, new MemoryObjectStore);
        Queue::fake([ScanFileObject::class]);
        $scene = Appointments::scene();
        Turns::drainEvents();
        BlindFake::knows($scene->jobId, 'zakázka scény z přípravy testu; v rozhovoru ji Bára má z hledání nebo z open_jobs výsledku read_receipt, test ten krok vynechává');

        return new self($scene);
    }

    /** Totéž u kolegy z téže firmy, v jeho vlastním rozhovoru. */
    public function colleague(): self
    {
        $scene = Appointments::scene($this->scene->company, '602999888');
        Turns::drainEvents();

        return new self($scene);
    }

    /** Řemeslník pošle fotku do rozhovoru; s `$clean` ji kontrola virů už pustila. */
    public function photo(string $bytes, bool $clean = true): string
    {
        $entry = (string) Str::uuid7();
        $sent = app(ConversationFiles::class)->append($this->scene->tradesman(), $entry, FileFixtures::stream($bytes), null);
        if (! $sent->ok()) {
            throw new RuntimeException((string) $sent->reason);
        }
        $file = CompanyContext::run($this->scene->company->id, fn () => UserContext::run(
            $this->scene->workerId, fn () => ConversationEntry::query()->findOrFail($entry)->body['file_id'],
        ));
        if (! is_string($file)) {
            throw new RuntimeException('Záznam rozhovoru nenese fotku.');
        }
        if ($clean) {
            app(Files::class)->recordScan(Actor::system($this->scene->company->id), $file, ScanStatus::Clean);
        }

        return $file;
    }

    /** Čistá fotka z rozhovoru s obsahem podle jména. */
    public function png(string $name): string
    {
        return $this->photo(FileFixtures::png($name));
    }

    /** @param  array<string, mixed>  $input */
    public static function call(string $file, array $input = []): Reply
    {
        return Reply::withToolCall(ReadReceiptTool::NAME, ['file_id' => $file, ...$input]);
    }

    /** Text výsledku `$call`. volání nástroje v tahu. */
    public static function result(FakeModel $model, int $call = 0): string
    {
        return ReplyTurns::results($model)[$call][0];
    }

    /** Četl se v tahu obsah fotky modelem (placené čtení)? */
    public static function paid(FakeModel $model): bool
    {
        return in_array(ReceiptReader::PURPOSE, array_column($model->prompts(), 'purpose'), true);
    }

    /** @return list<array{type: string, aggregate_id: string, payload: array<string, mixed>}> události `cost.receipt_{$name}` */
    public function events(string $name): array
    {
        return CompanyActions::events($this->scene->company, "cost.receipt_{$name}");
    }

    /**
     * Řemeslník napíše větu, Bára zavolá `read_receipt` (s `$input` navíc) a účtenku přečte `$reading`; tah končí větou.
     *
     * @param  array<string, mixed>  $input
     */
    public function read(string $file, ?Reply $reading = null, array $input = [], string $said = 'Zapiš tu účtenku.'): FakeModel
    {
        return $this->turn($said, [
            Reply::withToolCall(ReadReceiptTool::NAME, ['file_id' => $file, ...$input], id: 'call_receipt'),
            ...($reading === null ? [] : [$reading]),
        ]);
    }

    /**
     * Jeden tah po větě řemeslníka s připravenými odpověďmi modelu; tah končí větou.
     *
     * @param  list<Reply>  $replies
     */
    public function turn(string $said, array $replies): FakeModel
    {
        $model = FakeModel::swap([...$replies, Reply::withText('Hotovo.')]);
        Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => $said]);
        TradesmanTurns::run($this->scene);

        return $model;
    }

    /**
     * Přečtená účtenka. Částky v `$fields` jsou v nejmenší jednotce měny jako v databázi, ať je testy porovnají
     * se zapsaným nákladem; model je opíše jako číslo, jak zní (123450 → 1234.5, #2080).
     *
     * @param  array<string, mixed>  $fields
     */
    public function receipt(array $fields = []): Reply
    {
        $read = [
            'is_receipt' => true, 'supplier' => 'Hornbach Brno', 'supplier_ico' => null, 'purchased_on' => '2026-11-20', 'total' => 123450,
            'currency' => 'CZK', 'vat_amount' => 21425, 'job' => 'overhead', 'job_id' => null, ...$fields,
        ];
        foreach (['total', 'vat_amount'] as $amount) {
            $read[$amount] = is_int($read[$amount]) ? $read[$amount] / 100 : $read[$amount];
        }

        return Reply::withText(json_encode($read, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** Náklad z věty bez dokladu; s `$job` false režie. */
    public function spoken(int $total = 123450, string $description = 'cesta k Novákovi', bool $job = true): string
    {
        $result = CompanyActions::run($this->scene->company, new RecordCost(
            CostOrigin::Spoken, null, $job ? $this->scene->jobId : null, null, null, $total, 'CZK', null, [], $description,
        ), actor: $this->scene->tradesman());

        $cost = CompanyActions::string($result->data['cost_id'] ?? null, 'Náklad z věty se nezapsal.');
        BlindFake::knows($cost, 'náklad z věty z přípravy testu; v rozhovoru ho Bára má z výsledku record_cost nebo z nabídky read_receipt (paměť nástrojů, ToolMemoryCostsTest)');

        return $cost;
    }

    /** @return list<string> */
    public function costIds(): array
    {
        return CompanyContext::run($this->scene->company->id, fn () => DB::table('costs')->orderBy('created_at')->orderBy('id')->pluck('id')->all());
    }

    /** @return list<array<string, mixed>> */
    public function costs(): array
    {
        return CompanyContext::run($this->scene->company->id, fn () => DB::table('costs')->orderBy('created_at')->orderBy('id')
            ->get(['file_id', 'job_id', 'total', 'origin'])->map(fn (object $row) => (array) $row)->all());
    }

    public function jobTitle(): string
    {
        return (string) CompanyContext::run($this->scene->company->id, fn () => DB::table('jobs')->where('id', $this->scene->jobId)->value('title'));
    }
}
