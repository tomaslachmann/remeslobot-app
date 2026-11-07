<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Conversation\Conversation;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Conversation\ChangeSentences;
use Tests\Support\Conversations;
use Tests\Support\Proposals;

/*
 * Data věty o změnách nesou i zprávy řemeslníka, na které změny odpovídají (#590): vstupy tahu,
 * který změny napsal, i když je řemeslník psal před Minule. Změnou ani věcí nejsou. Tah zapisuje
 * vlastní spojení mimo transakci testu, proto čistá databáze.
 */

uses(CleanDatabase::class);

const ANSWERED_GREETING = '019a4f6e-8b7a-7c3d-9e2f-1a2b3c4d5e71';

const ANSWERED_QUESTION = '019a4f6e-8b7a-7c3d-9e2f-1a2b3c4d5e72';

beforeEach(function () {
    $this->travelTo('2026-11-09 08:15:00');
    $this->company = Companies::create('Hájek podlahy');
    $this->userId = Proposals::tradesman($this->company);
    $this->model = FakeModel::swap();
});

it('model dostane zprávu, na kterou změny odpovídají, i z doby před Minule; do změn ani počtů nepatří', function () {
    $tradesman = Actor::tradesman($this->company->id, $this->userId);
    Conversations::append($tradesman, $this->userId, 'text_user', ['text' => 'Ahoj.'], entryId: ANSWERED_GREETING);
    Conversations::append($tradesman, $this->userId, 'text_user', ['text' => 'Kdy jsem byl u Novákové?'], entryId: ANSWERED_QUESTION);
    // Svou otázku viděl na obrazovce: Minule je za ní.
    expect(UserContext::run($this->userId, fn () => CompanyContext::run($this->company->id, fn () => app(Conversation::class)->markSeen($tradesman, 2)))->ok())->toBeTrue();
    // Tah vzal jen druhou zprávu (první odpověděl dřív) a odpověď napsal po Minule.
    $turn = app(TurnJournal::class)->start($this->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $this->userId, ANSWERED_GREETING, ANSWERED_QUESTION, 'test');
    Conversations::append(Actor::assistantFor($this->company->id, $this->userId), $this->userId, 'text_assistant', ['text' => 'U Novákové jsi byl 28. 10.'], turnId: $turn?->id);
    $this->model->push(ChangeSentences::reply('U Novákové jsi byl 28. 10.'));

    ChangeSentences::prepare($this->company->id, $this->userId);

    $data = ChangeSentences::data(ChangeSentences::prompts($this->model)[0]);
    expect($turn)->not->toBeNull()
        ->and($data['changes_total'])->toBe(1)
        ->and(array_column($data['changes'], 'author'))->toBe(['assistant'])
        ->and(array_column($data['changes'], 'text'))->toBe(['U Novákové jsi byl 28. 10.'])
        ->and($data['tradesman_messages'])->toBe([['source' => 'app', 'received_at' => '2026-11-09T08:15:00+00:00', 'body' => 'Kdy jsem byl u Novákové?']]);
});

it('odpověď bez tahu na žádnou jeho zprávu neodpovídá: klíč chybí', function () {
    Conversations::append(Actor::tradesman($this->company->id, $this->userId), $this->userId, 'text_user', ['text' => 'Kdy jsem byl u Novákové?']);
    Conversations::assistantText($this->company, $this->userId, 'Novák zaplatil fakturu.');
    $this->model->push(ChangeSentences::reply('Novák zaplatil fakturu.'));

    ChangeSentences::prepare($this->company->id, $this->userId);

    expect(ChangeSentences::data(ChangeSentences::prompts($this->model)[0]))->not->toHaveKey('tradesman_messages');
});
