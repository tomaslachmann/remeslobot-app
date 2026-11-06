<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Events\EventConsumers;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Conversation\RecordingStream;
use Tests\Support\Conversations;
use Tests\Support\Proposals;

/*
 * Rozhovor řemeslníka a log událostí (#219): zpráva řemeslníka spustí tah `tradesman`, návrh nad
 * rozhovorem se do něj připíše jako odkaz a aplikace dostane signál, že přibyl záznam.
 * Konzumenti vidí jen commitnuté události, proto čistá databáze.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->company = Companies::create('Hájek podlahy');
    $this->userId = Proposals::tradesman($this->company);
    RecordingStream::install();
    // Konzumenti začínají od teď: první běh založí kurzory.
    app(EventConsumers::class)->run();
});

/** @return list<array{string, string|null}> druh záznamu a odkaz na návrh */
function flowEntries(string $companyId, string $userId): array
{
    return UserContext::run($userId, fn () => CompanyContext::run($companyId, fn () => DB::table('conversation_entries')->orderBy('seq')->get()
        ->map(fn (object $entry) => [$entry->kind, $entry->proposal_id])->all()));
}

it('zpráva řemeslníka pošle job tahu v režimu tradesman nad jeho rozhovorem; záznam parťáka tah nespustí', function () {
    Queue::fake();
    Conversations::append(Actor::tradesman($this->company->id, $this->userId), $this->userId, 'text_user', ['text' => 'Co mám zítra?']);
    Conversations::assistantText($this->company, $this->userId);

    app(EventConsumers::class)->run();

    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => [$job->companyId, $job->subjectType, $job->subjectId, $job->mode]
        === [$this->company->id, 'conversation', $this->userId, AssistantMode::Tradesman]);
    Queue::assertPushed(RunAssistantTurn::class, 1);
});

it('návrh nad rozhovorem se do něj připíše jako odkaz systémem a aplikace dostane entry_added', function () {
    $proposal = Proposals::id(Proposals::raise($this->company, 'question', ['kind' => 'text', 'text' => 'Mám Novákové napsat, že přijdeš v pátek?', 'options' => ['ano', 'ne']], $this->userId, subjectType: 'conversation'));

    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();

    expect(flowEntries($this->company->id, $this->userId))->toBe([['proposal_ref', $proposal]])
        ->and(RecordingStream::messages())->toBe(['entry_added:1'])
        ->and(RecordingStream::$published[0])->company->toBe($this->company->id)->user->toBe($this->userId);
});

it('návrh nad místností zákazníka do rozhovoru řemeslníka nepatří', function () {
    Proposals::question($this->company, Proposals::room($this->company));

    app(EventConsumers::class)->run();

    expect(flowEntries($this->company->id, $this->userId))->toBe([]);
});

it('návrh nad rozhovorem uživatele jiné firmy nevznikne: subjekt pro firmu neexistuje (404)', function () {
    $other = Companies::create('Novák instalace');
    $stranger = Proposals::tradesman($other);

    expect(fn () => Proposals::raise($this->company, 'question', ['kind' => 'text', 'text' => 'Napsat Novákové?', 'options' => ['ano', 'ne']], $stranger, subjectType: 'conversation'))
        ->toThrow(ModelNotFoundException::class);
});
