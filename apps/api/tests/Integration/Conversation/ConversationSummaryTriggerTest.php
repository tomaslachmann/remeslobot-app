<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Modes\Tradesman\Summaries\ComposeConversationSummary;
use App\Domain\Assistant\Modes\Tradesman\Summaries\ConversationSummaryComposer;
use App\Domain\Assistant\Modes\Tradesman\Summaries\ConversationSummaryTrigger;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Events\EventConsumers;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Conversation\ConversationSummaries;
use Tests\Support\Conversation\RecordingStream;
use Tests\Support\Conversations;
use Tests\Support\Proposals;

/*
 * Shrnutí dlouhého rozhovoru (#807): po 30 záznamech od posledního shrnutí požádá log událostí
 * o job ve frontě `assistant` se zpožděním, žádný časovač. Model je fake. Konzumenti vidí jen
 * commitnuté události, proto čistá databáze.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->company = Companies::create('Hájek podlahy');
    $this->userId = Proposals::tradesman($this->company);
    RecordingStream::install();
    config(['ai.conversation_summary.enabled' => true]);
    // Konzumenti začínají od teď: první běh založí kurzory.
    app(EventConsumers::class)->run();
});

/** Záznamy rozhovoru podle pořadí: pořadí, druh, obsah (pod RLS vlastníka). */
function summaryEntriesSnapshot(string $companyId, string $userId): array
{
    return UserContext::run($userId, fn () => CompanyContext::run($companyId, fn () => ConversationEntry::query()->orderBy('seq')->get()
        ->map(fn (ConversationEntry $entry) => [$entry->seq, $entry->kind, $entry->body])->all()));
}

it('do 29 záznamů job nevznikne, třicátý ho pošle do fronty assistant se zpožděním', function () {
    Queue::fake();
    Conversations::assistantTexts($this->company, $this->userId, ConversationSummaryComposer::THRESHOLD - 1);
    app(EventConsumers::class)->run();
    Queue::assertNotPushed(ComposeConversationSummary::class);

    Conversations::assistantText($this->company, $this->userId);
    app(EventConsumers::class)->run();

    Queue::assertPushedOn('assistant', ComposeConversationSummary::class, fn (ComposeConversationSummary $job) => [$job->companyId, $job->userId, $job->delay]
        === [$this->company->id, $this->userId, ConversationSummaryTrigger::DELAY]);
    Queue::assertPushed(ComposeConversationSummary::class, 1);
});

it('počítá od konce posledního shrnutí, ne od začátku rozhovoru', function () {
    ConversationSummaries::keep($this->company->id, $this->userId, 1, 25);
    Queue::fake();
    Conversations::assistantTexts($this->company, $this->userId, 54);
    app(EventConsumers::class)->run();
    Queue::assertNotPushed(ComposeConversationSummary::class);

    Conversations::assistantText($this->company, $this->userId);
    app(EventConsumers::class)->run();

    Queue::assertPushed(ComposeConversationSummary::class, 1);
});

it('vypnuté shrnutí job nepošle', function () {
    config(['ai.conversation_summary.enabled' => false]);
    Queue::fake();
    Conversations::assistantTexts($this->company, $this->userId, ConversationSummaryComposer::THRESHOLD);
    app(EventConsumers::class)->run();

    Queue::assertNotPushed(ComposeConversationSummary::class);
});

it('třicátý záznam složí shrnutí a nechá nejnovější záznamy doslova; původní záznamy se nezmění', function () {
    $model = FakeModel::swap([ConversationSummaries::reply('Řešili jste dlažbu u Nováků (záznam 3).')]);
    Conversations::assistantTexts($this->company, $this->userId, ConversationSummaryComposer::THRESHOLD);
    $before = summaryEntriesSnapshot($this->company->id, $this->userId);

    // Synchronní fronta pustí job hned, jako by uplynulo zpoždění.
    app(EventConsumers::class)->run();

    $kept = ConversationSummaries::kept($this->company->id, $this->userId);
    $prompt = ConversationSummaries::prompts($model)[0];
    $data = ConversationSummaries::data($prompt);
    expect($kept?->text)->toBe('Řešili jste dlažbu u Nováků (záznam 3).')
        ->and([$kept?->from_seq, $kept?->to_seq])->toBe([1, ConversationSummaryComposer::THRESHOLD - ConversationSummaryComposer::KEPT_VERBATIM])
        ->and($data['previous_summary'])->toBeNull()
        ->and(array_column($data['entries'], 'seq'))->toBe(range(1, 20))
        ->and($data['entries'][0]['text'])->toBe('Hotovo 1.')
        ->and($prompt->tools)->toBe([])
        ->and(summaryEntriesSnapshot($this->company->id, $this->userId))->toBe($before);
});

it('opakovaný job bez nových záznamů model nevolá a shrnutí nezmění', function () {
    $model = FakeModel::swap([ConversationSummaries::reply('Řešili jste dlažbu.')]);
    Conversations::assistantTexts($this->company, $this->userId, ConversationSummaryComposer::THRESHOLD);
    ConversationSummaries::compose($this->company->id, $this->userId);
    $first = ConversationSummaries::kept($this->company->id, $this->userId);

    ConversationSummaries::compose($this->company->id, $this->userId);

    expect(ConversationSummaries::prompts($model))->toHaveCount(1)
        ->and(ConversationSummaries::kept($this->company->id, $this->userId)?->composed_at)->toEqual($first?->composed_at);
});

it('pod prahem job model nevolá, i když ve frontě čekal', function () {
    $model = FakeModel::swap();
    Conversations::assistantTexts($this->company, $this->userId, ConversationSummaryComposer::THRESHOLD - 1);

    ConversationSummaries::compose($this->company->id, $this->userId);

    expect($model->prompts())->toBe([])
        ->and(ConversationSummaries::kept($this->company->id, $this->userId))->toBeNull();
});

it('další shrnutí stojí na předchozím a navazuje na jeho konec', function () {
    Conversations::assistantTexts($this->company, $this->userId, 40);
    ConversationSummaries::keep($this->company->id, $this->userId, 1, 10, 'Řešili jste dlažbu.');
    $model = FakeModel::swap([ConversationSummaries::reply('Dlažba a teď i obklady.')]);

    ConversationSummaries::compose($this->company->id, $this->userId);

    $data = ConversationSummaries::data(ConversationSummaries::prompts($model)[0]);
    $kept = ConversationSummaries::kept($this->company->id, $this->userId);
    expect($data['previous_summary'])->toBe(['from_seq' => 1, 'to_seq' => 10, 'text' => 'Řešili jste dlažbu.'])
        ->and(array_column($data['entries'], 'seq'))->toBe(range(11, 30))
        ->and([$kept?->from_seq, $kept?->to_seq, $kept?->text])->toBe([1, 30, 'Dlažba a teď i obklady.']);
});

it('po výmazu nebo výpadku se nedohání celá historie, jen poslední záznamy', function () {
    $total = ConversationSummaryComposer::MAX_ENTRIES + 20;
    Conversations::assistantTexts($this->company, $this->userId, $total);
    $model = FakeModel::swap([ConversationSummaries::reply('Dlouhý rozhovor.')]);

    ConversationSummaries::compose($this->company->id, $this->userId);

    $to = $total - ConversationSummaryComposer::KEPT_VERBATIM;
    expect(array_column(ConversationSummaries::data(ConversationSummaries::prompts($model)[0])['entries'], 'seq'))
        ->toBe(range($to - ConversationSummaryComposer::MAX_ENTRIES + 1, $to));
});

it('při mezeře v záznamech shrnutí netvrdí, že je pokrývá: začátek se posune', function () {
    $total = ConversationSummaryComposer::MAX_ENTRIES + 40;
    Conversations::assistantTexts($this->company, $this->userId, $total);
    ConversationSummaries::keep($this->company->id, $this->userId, 1, 10);
    $model = FakeModel::swap([ConversationSummaries::reply('Dlouhý rozhovor.')]);

    ConversationSummaries::compose($this->company->id, $this->userId);

    $to = $total - ConversationSummaryComposer::KEPT_VERBATIM;
    $kept = ConversationSummaries::kept($this->company->id, $this->userId);
    expect(ConversationSummaries::prompts($model))->toHaveCount(1)
        ->and([$kept?->from_seq, $kept?->to_seq])->toBe([$to - ConversationSummaryComposer::MAX_ENTRIES + 1, $to]);
});

it('job, který čekal ve frontě, po vypnutí shrnutí model nevolá', function () {
    $model = FakeModel::swap();
    Conversations::assistantTexts($this->company, $this->userId, ConversationSummaryComposer::THRESHOLD);
    config(['ai.conversation_summary.enabled' => false]);

    (new ComposeConversationSummary($this->company->id, $this->userId))->handle(app(ConversationSummaryComposer::class));

    expect($model->prompts())->toBe([]);
});

it('když model selže nebo vrátí nepoužitelnou odpověď, shrnutí nevznikne a nic se nerozbije', function (Closure $reply) {
    FakeModel::swap([$reply]);
    Conversations::assistantTexts($this->company, $this->userId, ConversationSummaryComposer::THRESHOLD);

    ConversationSummaries::compose($this->company->id, $this->userId);

    expect(ConversationSummaries::kept($this->company->id, $this->userId))->toBeNull();
})->with([
    'selhání modelu' => [fn () => throw ModelFailed::because('výpadek')],
    'text místo JSON' => [fn () => Reply::withText('Řešili jste dlažbu.')],
    'prázdné shrnutí' => [fn () => ConversationSummaries::reply('   ')],
    'jiné písmo než latinka (#1209)' => [fn () => ConversationSummaries::reply('Řešili jste обычně dlažbu.')],
    'příliš dlouhé' => [fn () => ConversationSummaries::reply(Str::repeat('a', ConversationSummaryComposer::MAX_LENGTH + 1))],
]);

it('nad denním stropem pokusů se model nevolá, i když předchozí pokusy selhaly', function () {
    $replies = array_fill(0, ConversationSummaryComposer::DAILY_ATTEMPTS, fn () => throw ModelFailed::because('výpadek'));
    $model = FakeModel::swap($replies);
    Conversations::assistantTexts($this->company, $this->userId, ConversationSummaryComposer::THRESHOLD);

    foreach (range(0, ConversationSummaryComposer::DAILY_ATTEMPTS) as $attempt) {
        ConversationSummaries::compose($this->company->id, $this->userId);
    }

    expect($model->prompts())->toHaveCount(ConversationSummaryComposer::DAILY_ATTEMPTS);
});

it('tah Báry shrnutí nečeká a model kvůli němu nezavolá', function () {
    Queue::fake();
    Conversations::assistantTexts($this->company, $this->userId, ConversationSummaryComposer::THRESHOLD);
    $model = FakeModel::swap();

    app(EventConsumers::class)->run();

    expect($model->prompts())->toBe([]);
    Queue::assertPushed(ComposeConversationSummary::class, fn (ComposeConversationSummary $job) => $job->delay === ConversationSummaryTrigger::DELAY);
});
