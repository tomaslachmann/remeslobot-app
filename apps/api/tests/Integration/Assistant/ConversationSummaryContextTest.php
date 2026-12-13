<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Conversation\ConversationSummaries;
use Tests\Support\Conversations;
use Tests\Support\Proposals;

/*
 * Co si Bára pamatuje v dalším tahu (#807): shrnutí a záznamy po něm, bez shrnutí okno posledních
 * vět ({@see ConversationTurnSubject::HISTORY_LIMIT}, #1991). Tah zapisuje kroky a záznamy volání vlastním spojením,
 * proto čistá databáze.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TradesmanTurns::install();
    config(['ai.conversation_summary.enabled' => true]);
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
});

/** Část o rozhovoru z prvního promptu tahu. */
function summaryConversation(FakeModel $model): array
{
    $system = $model->prompts()[0]->system;

    return json_decode(substr($system, (int) strpos($system, '{')), true, flags: JSON_THROW_ON_ERROR)['conversation'];
}

/** Texty historie v pořadí. */
function summaryHistory(array $conversation): array
{
    return array_column($conversation['history'], 'text');
}

it('tah dostane shrnutí a záznamy po jeho konci', function () {
    $total = 20 + ConversationTurnSubject::HISTORY_LIMIT + 5;
    Conversations::assistantTexts($this->scene->company, $this->scene->workerId, $total);
    ConversationSummaries::keep($this->scene->company->id, $this->scene->workerId, 1, 20, 'Řešili jste dlažbu u Nováků (záznam 3).');

    $conversation = summaryConversation(TradesmanTurns::ask($this->scene, 'Co Novákovi?', [Reply::withText('Dlažbu.')]));

    expect($conversation['history_summary'])->toBe(['from_seq' => 1, 'to_seq' => 20, 'text' => 'Řešili jste dlažbu u Nováků (záznam 3).'])
        ->and(summaryHistory($conversation))->toBe(array_map(fn (int $i) => "Hotovo {$i}.", range(21, $total)));
});

it('hned po shrnutí má tah pořád aspoň celé okno posledních vět doslova', function () {
    $window = ConversationTurnSubject::HISTORY_LIMIT;
    Conversations::assistantTexts($this->scene->company, $this->scene->workerId, $window + 10);
    ConversationSummaries::keep($this->scene->company->id, $this->scene->workerId, 1, $window);

    $conversation = summaryConversation(TradesmanTurns::ask($this->scene, 'Co Novákovi?', [Reply::withText('Dlažbu.')]));

    expect($conversation['history_summary']['to_seq'])->toBe($window)
        ->and(summaryHistory($conversation))->toBe(array_map(fn (int $i) => "Hotovo {$i}.", range(11, $window + 10)));
});

it('vypnuté shrnutí se v tahu neobjeví a platí okno', function () {
    Conversations::assistantTexts($this->scene->company, $this->scene->workerId, 45);
    ConversationSummaries::keep($this->scene->company->id, $this->scene->workerId, 1, 20);
    config(['ai.conversation_summary.enabled' => false]);

    $conversation = summaryConversation(TradesmanTurns::ask($this->scene, 'Co Novákovi?', [Reply::withText('Dlažbu.')]));

    expect($conversation)->not->toHaveKey('history_summary')
        ->and(summaryHistory($conversation))->toBe(array_map(fn (int $i) => "Hotovo {$i}.", range(46 - ConversationTurnSubject::HISTORY_LIMIT, 45)));
});

it('tah nevidí shrnutí kolegy', function () {
    $colleague = Proposals::tradesman($this->scene->company);
    Conversations::assistantTexts($this->scene->company, $this->scene->workerId, 3);
    Conversations::assistantTexts($this->scene->company, $colleague, 1);
    ConversationSummaries::keep($this->scene->company->id, $colleague, 1, 1, 'Poznámky kolegy.');

    $conversation = summaryConversation(TradesmanTurns::ask($this->scene, 'Co Novákovi?', [Reply::withText('Dlažbu.')]));

    expect($conversation)->not->toHaveKey('history_summary');
});

it('bez shrnutí zůstává okno posledních vět a klíč chybí', function () {
    $window = ConversationTurnSubject::HISTORY_LIMIT;
    Conversations::assistantTexts($this->scene->company, $this->scene->workerId, $window + 5);

    $conversation = summaryConversation(TradesmanTurns::ask($this->scene, 'Co Novákovi?', [Reply::withText('Dlažbu.')]));

    expect($conversation)->not->toHaveKey('history_summary')
        ->and(summaryHistory($conversation))->toBe(array_map(fn (int $i) => "Hotovo {$i}.", range(6, $window + 5)));
});

it('když shrnutí stojí, má historie po něm strop', function () {
    Conversations::assistantTexts($this->scene->company, $this->scene->workerId, 65);
    ConversationSummaries::keep($this->scene->company->id, $this->scene->workerId, 1, 10);

    $conversation = summaryConversation(TradesmanTurns::ask($this->scene, 'Co Novákovi?', [Reply::withText('Dlažbu.')]));

    expect($conversation['history_summary']['to_seq'])->toBe(10)
        ->and(summaryHistory($conversation))->toBe(array_map(fn (int $i) => "Hotovo {$i}.", range(26, 65)));
});

it('shrnutí, které sahá až k prvnímu vstupu tahu nebo za něj, se nepoužije a platí okno', function (int $toSeq) {
    Conversations::assistantTexts($this->scene->company, $this->scene->workerId, 5);
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Co Novákovi?']);
    Conversations::assistantTexts($this->scene->company, $this->scene->workerId, 20);
    ConversationSummaries::keep($this->scene->company->id, $this->scene->workerId, 1, $toSeq);
    $model = FakeModel::swap([Reply::withText('Dlažbu.')]);

    TradesmanTurns::run($this->scene);

    $conversation = summaryConversation($model);
    expect($conversation)->not->toHaveKey('history_summary')
        ->and(summaryHistory($conversation))->toBe(array_map(fn (int $i) => "Hotovo {$i}.", range(1, 5)));
})->with(['přesně první vstup' => 6, 'za prvním vstupem' => 15]);
