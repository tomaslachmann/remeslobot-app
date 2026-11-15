<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnState;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Conversation\Conversation;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Str;
use Tests\Support\Actions\SetRawTimezone;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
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
        ->and($data['tradesman_messages'])->toBe([['id' => ANSWERED_QUESTION, 'source' => 'app', 'received_at' => '2026-11-09T09:15:00+01:00', 'body' => 'Kdy jsem byl u Novákové?']]);
});

it('všechny časy v datech věty mají jedno pásmo a tvar: zpráva, Minule i změny (#663)', function () {
    CompanyActions::run($this->company, new SetRawTimezone('Asia/Tokyo'));
    $tradesman = Actor::tradesman($this->company->id, $this->userId);
    Conversations::append($tradesman, $this->userId, 'text_user', ['text' => 'Kdy jsem byl u Novákové?'], entryId: ANSWERED_QUESTION);
    // Viděl ji hned, jak ji napsal: Minule a čas zprávy jsou týž okamžik a mají vypadat stejně.
    expect(UserContext::run($this->userId, fn () => CompanyContext::run($this->company->id, fn () => app(Conversation::class)->markSeen($tradesman, 1)))->ok())->toBeTrue();
    $turn = app(TurnJournal::class)->start($this->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $this->userId, null, ANSWERED_QUESTION, 'test');
    $this->travel(2)->seconds();
    Conversations::append(Actor::assistantFor($this->company->id, $this->userId), $this->userId, 'text_assistant', ['text' => 'U Novákové jsi byl 28. 10.'], turnId: $turn?->id);
    $this->model->push(ChangeSentences::reply('U Novákové jsi byl 28. 10.'));

    ChangeSentences::prepare($this->company->id, $this->userId);

    $data = ChangeSentences::data(ChangeSentences::prompts($this->model)[0]);
    expect($data['tradesman_messages'][0]['received_at'])->toBe('2026-11-09T17:15:00+09:00')
        ->and($data['seen_at'])->toBe($data['tradesman_messages'][0]['received_at'])
        ->and($data['changes'][0]['at'])->toBe('2026-11-09T17:15:02+09:00');
});

it('odpověď bez tahu na žádnou jeho zprávu neodpovídá: klíč chybí', function () {
    Conversations::append(Actor::tradesman($this->company->id, $this->userId), $this->userId, 'text_user', ['text' => 'Kdy jsem byl u Novákové?']);
    Conversations::assistantText($this->company, $this->userId, 'Novák zaplatil fakturu.');
    $this->model->push(ChangeSentences::reply('Novák zaplatil fakturu.'));

    ChangeSentences::prepare($this->company->id, $this->userId);

    expect(ChangeSentences::data(ChangeSentences::prompts($this->model)[0]))->not->toHaveKey('tradesman_messages');
});

it('tah kolegy ve firmě: klíč chybí, kolegovi jeho zpráva v datech zůstane', function () {
    $colleague = Companies::user();
    Companies::addMember($this->company, $colleague);
    $question = answeredQuestion($this->company->id, $colleague->id, 'Kolik dlužím Horákovi?');
    $turnId = finishedConversationTurn($this->company->id, $colleague->id, null, $question);
    answeredReply($this->company->id, $this->userId, 'Novák zaplatil fakturu.', $turnId);
    answeredReply($this->company->id, $colleague->id, 'Horákovi nedlužíš nic.', $turnId);
    $this->model->push(ChangeSentences::reply('Novák zaplatil fakturu.'), ChangeSentences::reply('Horákovi nedlužíš nic.'));

    ChangeSentences::prepare($this->company->id, $this->userId);
    ChangeSentences::prepare($this->company->id, $colleague->id);

    [$mine, $theirs] = array_map(ChangeSentences::data(...), ChangeSentences::prompts($this->model));
    expect($mine['changes_total'])->toBe(1)
        ->and($mine)->not->toHaveKey('tradesman_messages')
        ->and(array_column($theirs['tradesman_messages'], 'body'))->toBe(['Kolik dlužím Horákovi?']);
});

it('tah místnosti: klíč chybí', function () {
    // Tah místnosti má v kurzoru zprávu místnosti a v rozhovoru by nic nenašel. Kurzor tu schválně
    // ukazuje na záznam rozhovoru, aby test hlídal filtr subjektu, ne to, že se ID nepotkají.
    $question = answeredQuestion($this->company->id, $this->userId, 'Kdy jsem byl u Novákové?');
    $turn = app(TurnJournal::class)->start($this->company->id, AssistantMode::Customer, RoomTurnSubject::NAME, Proposals::room($this->company), null, $question, 'test');
    answeredReply($this->company->id, $this->userId, 'Novák zaplatil fakturu.', $turn?->id);
    $this->model->push(ChangeSentences::reply('Novák zaplatil fakturu.'));

    ChangeSentences::prepare($this->company->id, $this->userId);

    $data = ChangeSentences::data(ChangeSentences::prompts($this->model)[0]);
    expect($turn)->not->toBeNull()
        ->and($data['changes_total'])->toBe(1)
        ->and($data)->not->toHaveKey('tradesman_messages');
});

it('tah druhé firmy u člena obou firem: klíč chybí, ve druhé firmě zpráva v datech zůstane', function () {
    $second = Companies::create('Novák instalace');
    $userId = Companies::memberOfBoth($this->company, $second)->id;
    $question = answeredQuestion($second->id, $userId, 'Kolik dlužím Horákovi?');
    $turnId = finishedConversationTurn($second->id, $userId, null, $question);
    answeredReply($this->company->id, $userId, 'Novák zaplatil fakturu.', $turnId);
    answeredReply($second->id, $userId, 'Horákovi nedlužíš nic.', $turnId);
    $this->model->push(ChangeSentences::reply('Novák zaplatil fakturu.'), ChangeSentences::reply('Horákovi nedlužíš nic.'));

    ChangeSentences::prepare($this->company->id, $userId);
    ChangeSentences::prepare($second->id, $userId);

    [$here, $there] = array_map(ChangeSentences::data(...), ChangeSentences::prompts($this->model));
    expect($here['changes_total'])->toBe(1)
        ->and($here)->not->toHaveKey('tradesman_messages')
        ->and(array_column($there['tradesman_messages'], 'body'))->toBe(['Kolik dlužím Horákovi?']);
});

it('12 zpráv ve dvou tazích nad překrytým rozsahem: zůstane posledních 10 v pořadí, bez dvojic', function () {
    $ids = array_map(fn (int $number) => answeredQuestion($this->company->id, $this->userId, "Zpráva {$number}"), range(1, 12));
    // Druhý tah je kratší než strop: bez odstranění dvojic by v posledních deseti zůstaly dvojice z překryvu.
    $first = finishedConversationTurn($this->company->id, $this->userId, null, $ids[9]);
    $second = finishedConversationTurn($this->company->id, $this->userId, $ids[5], $ids[11]);
    answeredReply($this->company->id, $this->userId, 'První odpověď.', $first);
    answeredReply($this->company->id, $this->userId, 'Druhá odpověď.', $second);
    $this->model->push(ChangeSentences::reply('Dvě odpovědi.'));

    ChangeSentences::prepare($this->company->id, $this->userId);

    $data = ChangeSentences::data(ChangeSentences::prompts($this->model)[0]);
    expect($data['changes_total'])->toBe(2)
        ->and(array_column($data['tradesman_messages'], 'body'))->toBe(array_map(fn (int $number) => "Zpráva {$number}", range(3, 12)));
});

/** Zpráva řemeslníka v jeho rozhovoru; vrátí její ID. */
function answeredQuestion(string $companyId, string $userId, string $text): string
{
    $entryId = (string) Str::uuid7();
    Conversations::append(Actor::tradesman($companyId, $userId), $userId, 'text_user', ['text' => $text], entryId: $entryId);

    return $entryId;
}

/** Odpověď parťáka v rozhovoru uživatele, kterou napsal tah `$turnId`. */
function answeredReply(string $companyId, string $userId, string $text, ?string $turnId): void
{
    Conversations::append(Actor::assistantFor($companyId, $userId), $userId, 'text_assistant', ['text' => $text], turnId: $turnId);
}

/** Skončený tah rozhovoru nad vstupy po `$afterId` až po `$lastId` (na subjektu smí běžet jen jeden); vrátí jeho ID. */
function finishedConversationTurn(string $companyId, string $userId, ?string $afterId, string $lastId): string
{
    $journal = app(TurnJournal::class);
    $turn = $journal->start($companyId, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $userId, $afterId, $lastId, 'test') ?? throw new LogicException('Na subjektu běží jiný tah.');
    $journal->finish($turn, TurnState::Done);

    return $turn->id;
}
