<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Company\Company;
use App\Domain\Conversation\Kinds\ProposalRef\ProposalEntries;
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
 * odeslany text“): Bára se zeptala, řemeslník odpověděl a ona pokračuje stejně jako po odeslaném textu.
 * Ťuknutí bublinu za něj nepíše: vstupem tahu je výsledek karty od systému s jeho odpovědí (zakladatel 6. 12. 2026:
 * „Stav na kartě, žádná bublina (Doporučeno)“, #1828); jeho zprávou zůstávají jen slova, která do karty sám napsal.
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
    Turns::drainEvents();
}

function conversationQuestion(Company $company, string $userId, array $payload = ['kind' => 'text', 'text' => ANSWER_QUESTION, 'options' => ['Jany Novákové', 'Petra Nováka']]): string
{
    $proposal = Proposals::id(Proposals::raise($company, 'question', $payload, $userId, subjectType: 'conversation'));
    answerDrain();

    return $proposal;
}

/** @return array{question: string, asked_at: string} otázka položená v čase testu (pondělí 10:00 v pásmu firmy) */
function askedOnMonday(string $question): array
{
    return ['question' => $question, 'asked_at' => '2026-11-09T10:00:00+01:00'];
}

/** @return list<array<string, mixed>> vstupy prvního volání modelu, jak je dostane Bára */
function answerInputs(FakeModel $model): array
{
    return json_decode(Turns::inputsOf($model->prompts()[0]), true, flags: JSON_THROW_ON_ERROR);
}

/** Výsledek karty od systému, který spouští tah (#1828). */
const ANSWER_OUTCOME = ['proposal_outcome', ['starts_turn' => true]];

/** @return array<string, mixed> výtah výsledku otázky ve vstupu tahu s odpovědí `$option` ťuknutím */
function tappedOutcome(string $option): array
{
    return ['type' => 'question', 'answer' => $option, 'answered_via' => 'card', 'result' => 'answered'];
}

/** @return list<array{string, array<string, mixed>}> druh a obsah záznamů rozhovoru */
function answerEntries(Appointments $scene): array
{
    return TradesmanTurns::entries($scene);
}

it('odpověď tlačítkem není jeho bublina: výsledek od systému pošle tah stejně jako odeslaný text', function () {
    $proposal = conversationQuestion($this->scene->company, $this->scene->workerId);
    Proposals::answer($this->scene->company, $this->scene->workerId, $proposal, ['option' => 'Jany Novákové']);

    answerDrain();

    expect(answerEntries($this->scene))->toEqual([['proposal_ref', []], ANSWER_OUTCOME]);
    Queue::assertPushed(RunAssistantTurn::class, 1);
    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => [$job->subjectType, $job->subjectId] === ['conversation', $this->scene->workerId]);
});

it('odpověď vlastními slovy napsanými do karty je jeho zpráva', function () {
    $proposal = conversationQuestion($this->scene->company, $this->scene->workerId);
    Proposals::answer($this->scene->company, $this->scene->workerId, $proposal, ['text' => 'Toho instalatéra z Dlouhé']);

    answerDrain();

    expect(answerEntries($this->scene)[1])->toEqual(['text_user', ['text' => 'Toho instalatéra z Dlouhé']]);
});

it('Bára dostane odpověď ve výsledku karty, ví, na co se ptala, a dokončí, co rozdělala', function () {
    // Otázka se zakládá přímo: nezáleží na tom, kterým nástrojem ji Bára položila (#715).
    TradesmanTurns::ask($this->scene, 'Jaké má číslo Nováková?', [Reply::withText('Zeptám se tě.')]);
    answerDrain();
    $proposal = conversationQuestion($this->scene->company, $this->scene->workerId);
    Proposals::answer($this->scene->company, $this->scene->workerId, $proposal, ['option' => 'Jany Novákové']);
    answerDrain();

    $model = FakeModel::swap([Reply::withText('Jana má číslo 777 123 456.')]);
    TradesmanTurns::run($this->scene);

    expect(answerInputs($model))->toHaveCount(1)
        // Ťuknutí je jeho zpráva (ADR 0049 zásada 9): text i `id` pro tvrzení, bublina v rozhovoru ne (#1828).
        ->and(answerInputs($model)[0])->toMatchArray(['body' => 'Jany Novákové', 'in_reply_to' => askedOnMonday(ANSWER_QUESTION), 'outcome' => tappedOutcome('Jany Novákové')])
        ->and(answerInputs($model)[0])->toHaveKey('id')
        ->and(array_column(answerEntries($this->scene), 0))->toBe(['text_user', 'text_assistant', 'proposal_ref', 'proposal_outcome', 'text_assistant'])
        ->and(TradesmanTurns::outbound($this->scene->company))->toBe(0);

    // Další tah: ťuknutí je v historii jeho odpověď s `id` a zněním otázky (#1828); výsledek karty je jednou u odkazu,
    // bez odpovědi, kterou už nese jeho odpověď, a bez obsahu návrhu.
    $next = TradesmanTurns::ask($this->scene, 'Díky.', [Reply::withText('Není zač.')]);
    $history = json_decode(explode("\n", explode("\n\n", $next->prompts()[0]->system, 2)[0], 2)[1], true, flags: JSON_THROW_ON_ERROR)['conversation']['history'];
    $outcomes = array_values(array_filter($history, fn (array $said) => isset($said['outcome'])));
    $tapped = array_values(array_filter($history, fn (array $said) => ($said['text'] ?? null) === 'Jany Novákové'));

    expect($outcomes)->toHaveCount(1)
        ->and($outcomes[0])->toMatchArray(['author' => 'assistant', 'proposal_id' => $proposal, 'outcome' => ['type' => 'question', 'result' => 'answered']])
        ->and($tapped)->toHaveCount(1)
        ->and($tapped[0])->toHaveKey('id')
        ->and($tapped[0]['in_reply_to']['question'] ?? null)->toBe(ANSWER_QUESTION)
        ->and(array_column($history, 'proposal'))->toBe([])
        ->and(array_column($history, 'proposal_id'))->toBe([$proposal]);
});

it('otázku starší než okno historie si Bára pamatuje: odpověď ji nese s sebou', function () {
    $proposal = conversationQuestion($this->scene->company, $this->scene->workerId, ['kind' => 'text', 'text' => 'Mám Novákové potvrdit středu?', 'options' => ['Ano', 'Ne']]);
    Conversations::assistantTexts($this->scene->company, $this->scene->workerId, 25);
    Proposals::answer($this->scene->company, $this->scene->workerId, $proposal, ['option' => 'Ano']);
    answerDrain();

    $model = FakeModel::swap([Reply::withText('Potvrzuju středu.')]);
    TradesmanTurns::run($this->scene);

    expect(answerInputs($model)[0])->toMatchArray(['in_reply_to' => askedOnMonday('Mám Novákové potvrdit středu?'), 'outcome' => tappedOutcome('Ano')]);
});

it('v pondělí se zeptala, ve čtvrtek ťukne: Bára ví, kdy se ptala, ne že se ptá teď', function () {
    $proposal = conversationQuestion($this->scene->company, $this->scene->workerId, ['kind' => 'text', 'text' => 'Mám Novákové potvrdit středu?', 'options' => ['Ano', 'Ne']]);
    $this->travelTo(Appointments::at('2026-11-12 16:30'));
    Proposals::answer($this->scene->company, $this->scene->workerId, $proposal, ['option' => 'Ano']);
    answerDrain();

    $model = FakeModel::swap([Reply::withText('Dobře.')]);
    TradesmanTurns::run($this->scene);

    expect(answerInputs($model)[0])->toMatchArray(['in_reply_to' => askedOnMonday('Mám Novákové potvrdit středu?'), 'outcome' => tappedOutcome('Ano')])
        ->and(answerInputs($model)[0]['received_at'])->toStartWith('2026-11-12');
});

it('otázka položená až po jeho zprávě: k odpovědi patří, k dřívější zprávě ne', function () {
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Napiš Novákové.']);
    $proposal = conversationQuestion($this->scene->company, $this->scene->workerId, ['kind' => 'text', 'text' => 'Kterou Novákovou?', 'options' => ['Janu', 'Marii']]);
    Proposals::answer($this->scene->company, $this->scene->workerId, $proposal, ['option' => 'Janu']);
    answerDrain();

    $model = FakeModel::swap([Reply::withText('Dobře, Janě.')]);
    TradesmanTurns::run($this->scene);
    [$message, $answer] = answerInputs($model);

    expect($message)->toMatchArray(['body' => 'Napiš Novákové.'])->not->toHaveKey('in_reply_to')
        ->and($answer)->toMatchArray(['in_reply_to' => askedOnMonday('Kterou Novákovou?'), 'outcome' => tappedOutcome('Janu')]);
});

it('dvě otázky zodpovězené v opačném pořadí: každá odpověď ví, ke které patří', function () {
    $company = $this->scene->company;
    $worker = $this->scene->workerId;
    $first = conversationQuestion($company, $worker, ['kind' => 'text', 'text' => 'Potvrdit Novákové středu?', 'options' => ['Ano', 'Ne']]);
    $second = conversationQuestion($company, $worker, ['kind' => 'text', 'text' => 'Poslat Horákovi fakturu?', 'options' => ['Ano', 'Ne']]);
    Proposals::answer($company, $worker, $second, ['option' => 'Ne']);
    answerDrain();
    Proposals::answer($company, $worker, $first, ['option' => 'Ano']);
    answerDrain();

    $model = FakeModel::swap([Reply::withText('Středu potvrzuju, fakturu neposílám.')]);
    TradesmanTurns::run($this->scene);

    expect(array_map(fn (array $input) => [$input['outcome']['answer'], $input['in_reply_to']], answerInputs($model)))->toBe([
        ['Ne', askedOnMonday('Poslat Horákovi fakturu?')],
        ['Ano', askedOnMonday('Potvrdit Novákové středu?')],
    ]);
});

it('odpověď vlastními slovy má stejný limit jako odeslaná zpráva', function () {
    $company = $this->scene->company;
    $worker = $this->scene->workerId;
    $tooLong = conversationQuestion($company, $worker);
    $longest = conversationQuestion($company, $worker);

    $refused = Proposals::answer($company, $worker, $tooLong, ['text' => str_repeat('ž', PayloadFields::MESSAGE_MAX_LENGTH + 1)]);

    expect($refused->ok())->toBeFalse()
        ->and($refused->data['code'] ?? null)->toBe('invalid_answer')
        ->and(Proposals::answer($company, $worker, $longest, ['text' => str_repeat('ž', PayloadFields::MESSAGE_MAX_LENGTH)])->ok())->toBeTrue();
});

it('otázka bez tahu v rozhovoru: odpověď tah spustí stejně', function () {
    $proposal = conversationQuestion($this->scene->company, $this->scene->workerId);
    CompanyContext::run($this->scene->company->id, fn () => DB::connection(Connections::OWNER)->table('proposals')->where('id', $proposal)->update(['turn_id' => null]));
    Proposals::answer($this->scene->company, $this->scene->workerId, $proposal, ['option' => 'Petra Nováka']);

    answerDrain();

    expect(answerEntries($this->scene)[1])->toEqual(ANSWER_OUTCOME);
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
        ->and(array_column(answerInputs($model), 'body'))->toBe(['A hned jí napiš.', 'Jany Novákové'])
        ->and(answerInputs($model)[1]['outcome'])->toBe(tappedOutcome('Jany Novákové'));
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

    expect(array_column(answerEntries($this->scene), 0))->toBe(['proposal_ref', 'proposal_outcome']);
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

    expect(answerEntries($this->scene))->toEqual([['proposal_ref', []], ['proposal_ref', []], ANSWER_OUTCOME])
        ->and(Proposals::load($company, $old)->outcome?->value)->toBe('withdrawn');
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

it('karta z místnosti s ťuknutou možností: historie nese jeho odpověď i výsledek karty u téhož záznamu (#802, #1828)', function () {
    $room = Proposals::room($this->scene->company);
    $card = Proposals::id(Proposals::send($this->scene->company, Proposals::make('question', ['kind' => 'text', 'text' => ANSWER_QUESTION, 'options' => ['Jany Novákové', 'Petra Nováka']], $room,
        turnId: Turns::finished($this->scene->company, AssistantMode::Customer, $room))));
    answerDrain();
    Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['option' => 'Jany Novákové']);
    answerDrain();

    $next = TradesmanTurns::ask($this->scene, 'Díky.', [Reply::withText('Není zač.')]);
    $history = json_decode(explode("\n", explode("\n\n", $next->prompts()[0]->system, 2)[0], 2)[1], true, flags: JSON_THROW_ON_ERROR)['conversation']['history'];
    $outcomes = array_values(array_filter($history, fn (array $said) => isset($said['outcome'])));

    // Odkaz na kartu z místnosti v jeho rozhovoru není: výsledek nese výsledek od systému s jeho odpovědí, jednou a bez zdvojené odpovědi.
    expect($outcomes)->toHaveCount(1)
        ->and($outcomes[0])->toMatchArray(['text' => 'Jany Novákové', 'in_reply_to' => askedOnMonday(ANSWER_QUESTION)])
        ->and($outcomes[0])->toHaveKey('id')
        ->and($outcomes[0]['outcome'])->toMatchArray(['type' => 'question', 'result' => 'answered', 'room_id' => $room])
        ->and($outcomes[0]['outcome'])->toHaveKey('customer')
        ->and($outcomes[0]['outcome'])->not->toHaveKeys(['text', 'answer']);
});
