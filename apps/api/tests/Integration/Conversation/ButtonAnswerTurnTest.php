<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Company\Company;
use App\Domain\Conversation\Kinds\ProposalRef\ProposalEntries;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\ProposalStatus;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Conversations;
use Tests\Support\Proposals;

/*
 * Odpověď tlačítkem na otázku z rozhovoru (#703; zakladatel 8. 11. 2026: „ano - je to stejne jako
 * odeslany text“): Bára se zeptala, řemeslník odpověděl a ona pokračuje, jako by to napsal.
 * Konzumenti vidí jen commitnuté události, proto čistá databáze.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TradesmanTurns::install();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake();
    $this->scene = Appointments::scene();
    answerDrain();
});

const ANSWER_QUESTION = 'Telefonní číslo koho potřebuješ?';

/** Doběhne log událostí: odpověď, vyřízení, zápis do rozhovoru a job tahu jsou po sobě jdoucí kroky. */
function answerDrain(): void
{
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);
}

function conversationQuestion(Company $company, string $userId, array $payload = ['kind' => 'text', 'text' => ANSWER_QUESTION, 'options' => ['Jany Novákové', 'Petra Nováka']]): string
{
    $proposal = Proposals::id(Proposals::raise($company, 'question', $payload, $userId, subjectType: 'conversation'));
    answerDrain();

    return $proposal;
}

/** @return list<array{string, array<string, mixed>}> druh a obsah záznamů rozhovoru */
function answerEntries(Appointments $scene): array
{
    return TradesmanTurns::entries($scene);
}

it('odpověď tlačítkem je v rozhovoru řemeslníkova zpráva a pošle tah stejně jako odeslaný text', function () {
    $proposal = conversationQuestion($this->scene->company, $this->scene->workerId);
    Proposals::answer($this->scene->company, $this->scene->workerId, $proposal, ['option' => 'Jany Novákové']);

    answerDrain();

    expect(answerEntries($this->scene))->toEqual([['proposal_ref', []], ['text_user', ['text' => 'Jany Novákové']]]);
    Queue::assertPushed(RunAssistantTurn::class, 1);
    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => [$job->subjectType, $job->subjectId] === ['conversation', $this->scene->workerId]);
});

it('odpověď vlastními slovy je taky jeho zpráva', function () {
    $proposal = conversationQuestion($this->scene->company, $this->scene->workerId);
    Proposals::answer($this->scene->company, $this->scene->workerId, $proposal, ['text' => 'Toho instalatéra z Dlouhé']);

    answerDrain();

    expect(answerEntries($this->scene)[1])->toEqual(['text_user', ['text' => 'Toho instalatéra z Dlouhé']]);
});

it('Bára dostane odpověď jako jeho zprávu, ví, na co se ptala, a dokončí, co rozdělala', function () {
    TradesmanTurns::ask($this->scene, 'Jaké má číslo Nováková?', [
        Reply::withToolCall(AskTradesmanTool::NAME, ['question' => ANSWER_QUESTION, 'options' => ['Jany Novákové', 'Petra Nováka']], id: 'call_ask'),
        Reply::withText('Zeptám se tě.'),
    ]);
    answerDrain();
    $proposal = CompanyContext::run($this->scene->company->id, fn () => (string) DB::table('proposals')->where('type', 'question')->value('id'));
    Proposals::answer($this->scene->company, $this->scene->workerId, $proposal, ['option' => 'Jany Novákové']);
    answerDrain();

    $model = FakeModel::swap([Reply::withText('Jana má číslo 777 123 456.')]);
    TradesmanTurns::run($this->scene);

    $conversation = json_decode(explode("\n", $model->prompts()[0]->system, 2)[1], true, flags: JSON_THROW_ON_ERROR)['conversation'];
    $asked = array_values(array_filter($conversation['history'], fn (array $said) => isset($said['proposal'])));
    expect(Turns::inputsOf($model->prompts()[0]))->toContain('Jany Novákové')
        ->and($asked)->toHaveCount(1)
        ->and($asked[0]['author'])->toBe('assistant')
        ->and($asked[0]['proposal_id'])->toBe($proposal)
        ->and($asked[0]['proposal']['payload'])->toBe(['kind' => 'text', 'text' => ANSWER_QUESTION, 'options' => ['Jany Novákové', 'Petra Nováka']])
        ->and(array_column(answerEntries($this->scene), 0))->toBe(['text_user', 'text_assistant', 'proposal_ref', 'text_user', 'text_assistant'])
        ->and(TradesmanTurns::outbound($this->scene->company))->toBe(0);
});

it('otázka bez tahu v rozhovoru: odpověď tah spustí stejně', function () {
    $proposal = conversationQuestion($this->scene->company, $this->scene->workerId);
    CompanyContext::run($this->scene->company->id, fn () => DB::connection(Connections::OWNER)->table('proposals')->where('id', $proposal)->update(['turn_id' => null]));
    Proposals::answer($this->scene->company, $this->scene->workerId, $proposal, ['option' => 'Petra Nováka']);

    answerDrain();

    expect(answerEntries($this->scene)[1])->toEqual(['text_user', ['text' => 'Petra Nováka']]);
    Queue::assertPushed(RunAssistantTurn::class, 1);
});

it('odpověď a souběžně napsaná zpráva dají jeden tah se dvěma vstupy, druhý job nic nenajde', function () {
    $proposal = conversationQuestion($this->scene->company, $this->scene->workerId);
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'A hned jí napiš.']);
    Proposals::answer($this->scene->company, $this->scene->workerId, $proposal, ['option' => 'Jany Novákové']);
    answerDrain();
    Queue::assertPushed(RunAssistantTurn::class, 2);

    $model = FakeModel::swap([Reply::withText('Dobře, Jana.')]);
    TradesmanTurns::run($this->scene);
    TradesmanTurns::run($this->scene);

    expect($model->prompts())->toHaveCount(1)
        ->and(Turns::inputsOf($model->prompts()[0]))->toContain('A hned jí napiš.')->toContain('Jany Novákové');
});

it('opakované doručení události druhou zprávu ani druhý tah nezaloží', function () {
    $proposal = conversationQuestion($this->scene->company, $this->scene->workerId);
    Proposals::answer($this->scene->company, $this->scene->workerId, $proposal, ['option' => 'Jany Novákové']);
    answerDrain();

    $companyId = $this->scene->company->id;
    CompanyContext::run($companyId, function () use ($proposal) {
        $row = DB::table('domain_events')->where('type', 'proposal.settled')->where('aggregate_id', $proposal)->first();
        app(ProposalEntries::class)->handle(StoredEvent::fromRow($row, app(EventTypes::class)));
    });
    answerDrain();

    expect(array_column(answerEntries($this->scene), 0))->toBe(['proposal_ref', 'text_user']);
    Queue::assertPushed(RunAssistantTurn::class, 1);
});

it('nahrazená (stažená) otázka odpověď do rozhovoru nepíše, zodpovězená nástupkyně ano', function () {
    $company = $this->scene->company;
    $worker = $this->scene->workerId;
    $old = conversationQuestion($company, $worker);
    $replacement = Proposals::make('question', ['kind' => 'text', 'text' => 'Čí číslo?', 'options' => ['Jany', 'Petra']], $worker, subjectType: 'conversation');
    $next = Proposals::id(app(DomainProposals::class)->supersede(Actor::assistant($company->id), $old, $replacement));
    answerDrain();
    Proposals::answer($company, $worker, $next, ['option' => 'Jany']);

    answerDrain();

    expect(array_column(answerEntries($this->scene), 0))->toBe(['proposal_ref', 'proposal_ref', 'text_user'])
        ->and(answerEntries($this->scene)[2][1])->toBe(['text' => 'Jany']);
});

it('oznámení a otázka mimo rozhovor do rozhovoru odpověď nepíšou', function () {
    $worker = $this->scene->workerId;
    $company = $this->scene->company;
    $notice = Proposals::id(Proposals::raise($company, 'notice', ['text' => 'Nováková zrušila středu.'], $worker, subjectType: 'conversation'));
    $room = Proposals::question($company, Proposals::room($company));
    answerDrain();
    Proposals::answer($company, $worker, $notice, ['acknowledged' => true]);
    Proposals::answer($company, $worker, $room, ['option' => 'zítra']);

    answerDrain();

    expect(array_column(answerEntries($this->scene), 0))->toBe(['proposal_ref']);
    Queue::assertNotPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->subjectType === 'conversation');
});

it('kdo mezitím přestal být členem, odpověď firmě události nezastaví', function () {
    $proposal = conversationQuestion($this->scene->company, $this->scene->workerId);
    Proposals::answer($this->scene->company, $this->scene->workerId, $proposal, ['option' => 'Jany Novákové']);
    DB::connection(Connections::OWNER)->table('memberships')->where('user_id', $this->scene->workerId)->update(['state' => 'pending']);

    answerDrain();

    expect(Proposals::load($this->scene->company, $proposal)->status)->toBe(ProposalStatus::Answered)
        ->and(array_column(answerEntries($this->scene), 0))->toBe(['proposal_ref']);
    Queue::assertNotPushed(RunAssistantTurn::class);
});

it('izolace firem: odpověď v jedné firmě nepíše do rozhovoru ani nespouští tah v druhé', function () {
    $other = Companies::create('Novák instalace');
    $stranger = Proposals::tradesman($other);
    $proposal = conversationQuestion($this->scene->company, $this->scene->workerId);
    Proposals::answer($this->scene->company, $this->scene->workerId, $proposal, ['option' => 'Jany Novákové']);

    answerDrain();

    expect(Conversations::visible($other, $stranger))->toBe(0)
        ->and(UserContext::run($this->scene->workerId, fn () => CompanyContext::run($other->id, fn () => DB::table('conversation_entries')->count())))->toBe(0);
    Queue::assertNotPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->companyId === $other->id);
    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->companyId === $this->scene->company->id);
});

it('cizí firma odpověď na otázku z jiné firmy nedostane (404)', function () {
    $other = Companies::create('Novák instalace');
    $stranger = Proposals::tradesman($other);
    $proposal = conversationQuestion($this->scene->company, $this->scene->workerId);

    expect(fn () => Proposals::answer($other, $stranger, $proposal, ['option' => 'Jany Novákové']))
        ->toThrow(ModelNotFoundException::class);
});
