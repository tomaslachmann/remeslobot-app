<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Tradesman\Changes\PrepareChangeSentence;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Subjects\Conversation\EntryDigest;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\TradesmanSaid\TradesmanSaidClaim;
use App\Domain\Company\Company;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Kinds\ProposalRef\ProposalEntries;
use App\Domain\Conversation\Things\Things;
use App\Domain\Events\CueSubject;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\CardConversation;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Events\ProposalSettled;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\InitiatedBy;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Proposals;
use Tests\Support\Risk\RemoveMembership;
use Tests\Support\Rooms;

/*
 * Karta z tahu nad místností má po vyřízení místo v rozhovoru toho, kdo ji vyřídil (#802, zakladatel
 * 9. 11. 2026: „Zapsat, bez nového tahu (Recommended)“): Bára o ní v dalším tahu ví a po úspěšném
 * odeslání sama nic nepíše. Konzumenti vidí jen commitnuté události, proto čistá databáze.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    Proposals::registerTestModules();
    TradesmanTurns::install();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake();
    $this->scene = Appointments::scene();
    outcomeDrain();
});

function outcomeDrain(): void
{
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);
}

/** @param  array<string, mixed>  $input  vstup testovacího příkazu */
function outcomeRaise(Company $company, string $turnId, string $subjectType, string $subjectId, array $input = []): string
{
    $card = Proposals::id(Proposals::send($company, Proposals::make('approval', ['text' => 'Poslat odpověď?', 'command' => ['type' => 'test_command', 'input' => $input]], $subjectId, subjectType: $subjectType, turnId: $turnId)));
    outcomeDrain();

    return $card;
}

function outcomeDecide(Appointments $scene, string $card, string $decision): void
{
    Proposals::answer($scene->company, $scene->workerId, $card, ['decision' => $decision]);
    outcomeDrain();
}

/** Řemeslník po 24 hodinách ťukne na nabídnuté zrušení. */
function outcomeCancel(Appointments $scene, string $card, string $userId): void
{
    test()->travel(25)->hours();
    Proposals::followUp();
    expect(app(DomainProposals::class)->confirmCancel(Actor::tradesman($scene->company->id, $userId), $card, (string) Str::uuid7())->ok())->toBeTrue();
    outcomeDrain();
}

/** Joby tahu nad rozhovorem; tahy nad místností se nepočítají. */
function outcomeTurns(int $count): void
{
    expect(Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->subjectType === 'conversation'))->toHaveCount($count);
}

/** @return list<string> druhy záznamů rozhovoru řemeslníka */
function outcomeKinds(Appointments $scene): array
{
    return array_column(TradesmanTurns::entries($scene), 0);
}

/** Karta z tahu pro zákazníka nad novou místností; vrátí její ID. */
function customerCard(Appointments $scene, array $input = []): string
{
    $room = Proposals::room($scene->company);

    return outcomeRaise($scene->company, Turns::finished($scene->company, AssistantMode::Customer, $room), 'room', $room, $input);
}

function expectOutcomeWithoutTurn(Appointments $scene): void
{
    expect(TradesmanTurns::entries($scene))->toEqual([['proposal_outcome', []]]);
    outcomeTurns(0);
}

it('karta z tahu pro zákazníka: dokud čeká, v rozhovoru nic není', function () {
    customerCard($this->scene);

    expect(outcomeKinds($this->scene))->toBe([]);
    outcomeTurns(0);
});

it('karta z tahu pro zákazníka: po vyřízení je jen odkaz v rozhovoru toho, kdo ji vyřídil, a tah nevznikne', function (string $decision) {
    outcomeDecide($this->scene, $card = customerCard($this->scene), $decision);

    expectOutcomeWithoutTurn($this->scene);
    expect(TradesmanTurns::entries($this->scene))->toHaveCount(1);
    expect(UserContext::run($this->scene->workerId, fn () => CompanyContext::run($this->scene->company->id, fn () => ConversationEntry::query()->sole()->proposal_id)))->toBe($card);
})->with(['schválení' => 'approve', 'zamítnutí' => 'decline']);

it('neprovedené schválení: Bára napíše jednou a jen tomu, kdo kartu schválil; vstupem je výsledek od systému, ne věta za něj (#1820)', function () {
    $scene = $this->scene;
    $user = Companies::user();
    Companies::addMember($scene->company, $user);
    $colleague = $user->id;
    $approver = new Appointments($scene->company, $colleague, $scene->customerId, $scene->jobId);
    $other = Companies::create('Novák instalace');
    Companies::addMember($other, $user);
    $card = customerCard($scene, ['fail' => true]);

    expect(Proposals::answer($scene->company, $colleague, $card, ['decision' => 'approve'])->ok())->toBeTrue();
    outcomeDrain();

    expect(Proposals::load($scene->company, $card)->outcome)->toBe(SettlementOutcome::Failed);
    outcomeTurns(1);
    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->companyId === $scene->company->id
        && $job->subjectType === 'conversation' && $job->subjectId === $colleague && $job->mode === AssistantMode::Tradesman);

    $notice = 'Odpověď se neposlala. Podíváme se na ni spolu?';
    $model = FakeModel::swap([Reply::withText($notice)]);
    TradesmanTurns::run($approver);
    $inputs = json_decode(Turns::inputsOf($model->prompts()[0]), true, flags: JSON_THROW_ON_ERROR);
    expect($inputs)->toHaveCount(1)
        ->and($inputs[0])->toMatchArray(['from' => 'failed_decision', 'body' => ''])->not->toHaveKey('id')
        ->and($inputs[0]['in_reply_to'])->toMatchArray(['question' => 'Poslat odpověď?', 'failure_reason' => 'Testovací příkaz odmítnut.'])
        // Znění a důvod nese `in_reply_to`, výtah karty znění neopakuje; zpráva zákazníka v obalu vstupu není (#1717).
        // Odpověď a cestu nese výtah jedním pravidlem pro karty z místnosti i z jeho rozhovoru (#1828).
        ->and($inputs[0]['outcome'])->toMatchArray(['type' => 'approval', 'answer' => 'Schváleno, ale nešlo to: Testovací příkaz odmítnut.', 'answered_via' => 'card', 'result' => 'failed'])->not->toHaveKeys(['text', 'customer_message']);

    replayOutcome($scene, $card);
    TradesmanTurns::run($approver);

    outcomeTurns(1);
    expect($model->prompts())->toHaveCount(1)
        ->and(TradesmanTurns::entries($approver))->toBe([
            ['proposal_outcome', ['starts_turn' => true]],
            ['text_assistant', ['text' => $notice]],
        ])
        ->and(outcomeKinds($scene))->toBe([])
        ->and(Conversations::visible($other, $colleague))->toBe(0);
});

it('po odchodu schvalujícího neprovedená karta nezapíše nic a konzument pokračuje', function () {
    $scene = $this->scene;
    $card = customerCard($scene, ['fail' => true]);
    expect(Proposals::answer($scene->company, $scene->workerId, $card, ['decision' => 'approve'])->ok())->toBeTrue();
    expect(CompanyActions::run($scene->company, new RemoveMembership($scene->workerId))->ok())->toBeTrue();

    outcomeDrain();

    expect(Proposals::load($scene->company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(outcomeKinds($scene))->toBe([]);
    outcomeTurns(0);
    expect(app(EventConsumers::class)->blocked())->toBe([]);
});

it('dvě různé neprovedené karty za sebou dostanou každá jednu odpověď', function () {
    $scene = $this->scene;
    $model = FakeModel::swap([Reply::withText('První odpověď se neposlala.'), Reply::withText('Druhá odpověď se neposlala.')]);

    foreach (['fail', 'no_reason'] as $failure) {
        $card = customerCard($scene, [$failure => true]);
        outcomeDecide($scene, $card, 'approve');
        expect(Proposals::load($scene->company, $card)->outcome)->toBe(SettlementOutcome::Failed);
        TradesmanTurns::run($scene);
    }

    outcomeTurns(2);
    expect($model->prompts())->toHaveCount(2)
        ->and(array_values(array_filter(TradesmanTurns::entries($scene), fn (array $entry) => $entry[0] === 'text_assistant')))->toBe([
            ['text_assistant', ['text' => 'První odpověď se neposlala.']],
            ['text_assistant', ['text' => 'Druhá odpověď se neposlala.']],
        ]);
});

it('u neprovedené karty z místnosti bez člověka dostane Bára znění karty a důvod bez příjemce', function () {
    $scene = $this->scene;
    $room = (string) Rooms::hiddenCall($scene->company, 'hidden-call')->roomId;
    $turn = Turns::finished($scene->company, AssistantMode::Customer, $room);
    $call = CustomerReplyCommand::call(InitiatedBy::Reply, ['text' => 'Termín ještě ověřím.'], null);
    $card = Proposals::id(Proposals::send($scene->company, Proposals::make('approval', [
        'text' => 'Poslat odpověď?',
        'command' => ['type' => $call->name, 'input' => $call->input + ['channel' => 'phone']],
    ], $room, turnId: $turn)));
    outcomeDecide($scene, $card, 'approve');

    expect(Proposals::load($scene->company, $card)->outcome)->toBe(SettlementOutcome::Failed);
    outcomeTurns(1);
    $model = FakeModel::swap([Reply::withText('Odpověď k hovoru písemně neodešla.')]);
    TradesmanTurns::run($scene);
    $input = json_decode(Turns::inputsOf($model->prompts()[0]), true, flags: JSON_THROW_ON_ERROR)[0];

    expect($input['body'])->toBe('')
        ->and($input['in_reply_to'])->toMatchArray(['failure_reason' => 'Odpověď na hovor se říká v hovoru a písemně se neposílá.', 'approved_message' => 'Termín ještě ověřím.'])
        ->and($input['in_reply_to'])->not->toHaveKey('customer')
        // Znění schvalovací karty nese `question` už dřív (její `text`); `answer` ne: tu nese výtah karty (`outcome.answer`).
        ->and($input['in_reply_to'])->toMatchArray(['question' => 'Poslat odpověď?'])
        ->and($input['in_reply_to'])->not->toHaveKey('answer')
        ->and($input['outcome'])->not->toHaveKey('customer');
});

it('API: záznam výsledku karty aplikaci místo karty nedává, odkaz na návrh je null', function () {
    outcomeDecide($this->scene, customerCard($this->scene), 'approve');

    expect(TradesmanTurns::api($this->scene)[0])->toMatchArray(['kind' => 'proposal_outcome', 'proposal_id' => null, 'text' => null, 'block' => null, 'turn_id' => null]);
});

it('API: odkaz na kartu z rozhovoru s řemeslníkem pořád místo karty dává', function () {
    $scene = $this->scene;
    $card = outcomeRaise($scene->company, Turns::finished($scene->company, AssistantMode::Tradesman, $scene->workerId, 'conversation'), 'room', Proposals::room($scene->company));

    expect(TradesmanTurns::api($scene)[0])->toMatchArray(['kind' => 'proposal_ref', 'proposal_id' => $card]);
});

it('karta z tahu pro zákazníka: ťuknutí na zrušení má místo, stažení Bárou ne', function () {
    outcomeCancel($this->scene, customerCard($this->scene), $this->scene->workerId);
    expectOutcomeWithoutTurn($this->scene);

    $withdrawn = app(DomainProposals::class)->withdraw(Actor::assistant($this->scene->company->id), customerCard($this->scene), (string) Str::uuid7());
    outcomeDrain();

    expect($withdrawn->ok())->toBeTrue();
    expectOutcomeWithoutTurn($this->scene);
});

it('karta z tahu pro zákazníka: vyřídil ji kolega, záznam je v jeho rozhovoru a ne ve vlastníkově', function () {
    $colleague = Proposals::tradesman($this->scene->company);

    Proposals::answer($this->scene->company, $colleague, customerCard($this->scene), ['decision' => 'approve']);
    outcomeDrain();

    expect(Conversations::visible($this->scene->company, $colleague))->toBe(1)
        ->and(outcomeKinds($this->scene))->toBe([]);
    outcomeTurns(0);
});

it('karta z tahu hledání v šuplíku do rozhovoru toho, kdo ji vyřídil, nejde', function () {
    $company = $this->scene->company;
    $room = Proposals::room($company);

    outcomeDecide($this->scene, outcomeRaise($company, Turns::finished($company, AssistantMode::DrawerSearch, $room), 'room', $room), 'approve');

    expect(outcomeKinds($this->scene))->toBe([]);
    outcomeTurns(0);
});

it('karta z myšlení Hlídače nad místností i zakázkou: po vyřízení je odkaz v rozhovoru toho, kdo ji vyřídil, a tah nevznikne (#1158)', function (string $subjectType) {
    $company = $this->scene->company;
    $subject = $subjectType === 'job' ? $this->scene->jobId : Proposals::room($company);

    outcomeDecide($this->scene, outcomeRaise($company, Turns::finished($company, AssistantMode::Watcher, $subject, $subjectType), $subjectType, $subject), 'approve');

    expectOutcomeWithoutTurn($this->scene);
})->with(['místnost' => 'room', 'zakázka' => 'job']);

it('výsledek karty není věc: nepočítá se a věta o změnách kvůli němu nevznikne', function () {
    config(['ai.change_sentence.prepare' => true]);

    outcomeDecide($this->scene, customerCard($this->scene), 'approve');

    expect(UserContext::run($this->scene->workerId, fn () => CompanyContext::run($this->scene->company->id, fn () => app(Things::class)->count(ConversationEntry::query()))))->toBe(0);
    Queue::assertNotPushed(PrepareChangeSentence::class);
});

it('Bára v dalším tahu výsledek karty má v historii a vstupem je jen nová zpráva řemeslníka', function () {
    outcomeDecide($this->scene, $card = customerCard($this->scene), 'approve');

    $model = TradesmanTurns::ask($this->scene, 'Ukaž mi tu odpověď.', [Reply::withText('Hned.')]);
    $inputs = json_decode(Turns::inputsOf($model->prompts()[0]), true, flags: JSON_THROW_ON_ERROR);

    expect($inputs)->toHaveCount(1)
        ->and($inputs[0]['body'])->toBe('Ukaž mi tu odpověď.')
        ->and(json_encode($model->prompts()[0], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))->toContain($card);
});

it('karta z myšlení Hlídače: další tah toho, kdo ji vyřídil, má v historii její znění i odpověď (#1158, review #1177 S2)', function () {
    $company = $this->scene->company;
    $turn = Turns::finished($company, AssistantMode::Watcher, $this->scene->jobId, 'job');
    $question = Proposals::id(Proposals::send($company, Proposals::make('question', ['kind' => 'text', 'text' => 'Mám Novákové připomenout fakturu?'], $this->scene->jobId, key: (string) Str::uuid7(), subjectType: 'job', turnId: $turn)));
    $notice = Proposals::id(Proposals::send($company, Proposals::make('notice', ['text' => 'Koupelna je hotová, ale není vyfakturovaná.'], $this->scene->jobId, key: (string) Str::uuid7(), subjectType: 'job', turnId: $turn)));
    outcomeDrain();
    Proposals::answer($company, $this->scene->workerId, $question, ['text' => 'Ano, zítra ráno.']);
    Proposals::answer($company, $this->scene->workerId, $notice, ['acknowledged' => true]);
    outcomeDrain();

    $model = TradesmanTurns::ask($this->scene, 'Připomněla jsi jí to?', [Reply::withText('Ještě ne.')]);

    expect(json_encode($model->prompts()[0], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))
        ->toContain('Mám Novákové připomenout fakturu?')
        ->toContain('Ano, zítra ráno.')
        ->toContain('Koupelna je hotová, ale není vyfakturovaná.');
});

function replayOutcome(Appointments $scene, string $card): void
{
    CompanyContext::run($scene->company->id, function () use ($card) {
        $row = DB::table('domain_events')->where('type', 'proposal.settled')->where('aggregate_id', $card)->first();
        app(ProposalEntries::class)->handle(StoredEvent::fromRow($row, app(EventTypes::class)));
    });
    outcomeDrain();
}

it('opakované zpracování vyřízené karty druhý záznam nezaloží', function () {
    outcomeDecide($this->scene, $card = customerCard($this->scene), 'approve');
    replayOutcome($this->scene, $card);

    expectOutcomeWithoutTurn($this->scene);
});

it('izolace firem: karta firmy A s tahem pro zákazníka firmy B do žádného rozhovoru nejde', function () {
    $other = Companies::create('Novák instalace');
    $company = $this->scene->company;
    $room = Proposals::room($company);

    outcomeDecide($this->scene, outcomeRaise($company, Turns::finished($other, AssistantMode::Customer, $room), 'room', $room, ['fail' => true]), 'approve');

    expect(outcomeKinds($this->scene))->toBe([]);
    outcomeTurns(0);
});

/*
 * Výsledek karty je záznam od systému (ADR 0049 zásady 4 a 5, #1820): tah spustí jen ten, který to má v obsahu,
 * a za slova řemeslníka neplatí.
 */

it('výsledek karty není výrok řemeslníka: tvrzení tradesman_said se o něj neopře (#1820)', function () {
    outcomeDecide($this->scene, customerCard($this->scene, ['fail' => true]), 'approve');
    $entry = UserContext::run($this->scene->workerId, fn () => CompanyContext::run($this->scene->company->id, fn () => ConversationEntry::query()->sole()));

    $support = UserContext::run($this->scene->workerId, fn () => CompanyContext::run($this->scene->company->id, fn () => app(ClaimKinds::class)
        ->onSide(TradesmanSaidClaim::NAME, tradesman: true)?->support(['kind' => TradesmanSaidClaim::NAME, 'conversation_entry_id' => $entry->id], new ScriptContent([], [], [], [], []))));

    expect($entry->kind)->toBe('proposal_outcome')
        ->and($support)->toBeNull();
});

it('výsledek karty s polem starts_turn false je chyba zápisu: výsledek, který tah nespouští, pole nemá (#1820)', function () {
    $result = Conversations::append(Actor::system($this->scene->company->id), $this->scene->workerId, 'proposal_outcome', ['starts_turn' => false], proposalId: customerCard($this->scene));

    expect($result->ok())->toBeFalse()
        ->and($result->rejectionCode(''))->toBe('invalid_entry');
});

/*
 * Karta bez tahu (založil ji kód: strop zpráv, víkendová práce, nepotvrzený termín) v žádném rozhovoru nevznikla, stejně
 * jako karta z místnosti (#1819, ADR 0049 zásada 10): výsledek dostane ten, kdo ji vyřídil. Úspěch je jen stav na kartě
 * („Stav na kartě, žádná bublina“), selhání řekne Bára jednou a podnět Hlídače nevznikne (jedna karta, jedna reakce, #1177).
 */

/** Karta bez tahu nad novou místností; vrátí její ID. */
function looseCard(Appointments $scene, array $input = []): string
{
    $payload = ['text' => 'Poslat odpověď?', 'command' => ['type' => 'test_command', 'input' => $input]];
    $card = Proposals::id(Proposals::send($scene->company, new RaiseProposal('approval', 'room', Proposals::room($scene->company), $payload, (string) Str::uuid7())));
    outcomeDrain();

    return $card;
}

/** Podnět Hlídače z vyřízení karty `$card`, jak by ho vzal konzument podnětů. */
function outcomeCue(Appointments $scene, string $card): ?CueSubject
{
    return CompanyContext::run($scene->company->id, function () use ($card): ?CueSubject {
        $row = DB::table('domain_events')->where('aggregate_id', $card)->where('type', (new ProposalSettled)->name())->sole();

        return (new ProposalSettled)->cueSubject(StoredEvent::fromRow($row, app(EventTypes::class)));
    });
}

it('karta bez tahu: po vyřízení je výsledek v rozhovoru toho, kdo ji vyřídil, a tah nevznikne (#1819)', function (string $decision, bool $cues) {
    outcomeDecide($this->scene, $card = looseCard($this->scene), $decision);

    expect(Proposals::load($this->scene->company, $card)->turn_id)->toBeNull();
    expectOutcomeWithoutTurn($this->scene);
    expect(outcomeCue($this->scene, $card) !== null)->toBe($cues);
})->with(['schválení' => ['approve', false], 'zamítnutí: podnět Hlídače jako dřív' => ['decline', true]]);

it('karta bez tahu neprovedená: Bára to řekne jednou s důvodem a podnět Hlídače nevznikne (#1819)', function () {
    $scene = $this->scene;
    $card = looseCard($scene, ['fail' => true]);
    outcomeDecide($scene, $card, 'approve');

    expect(Proposals::load($scene->company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(TradesmanTurns::entries($scene))->toEqual([['proposal_outcome', ['starts_turn' => true]]])
        ->and(outcomeCue($scene, $card))->toBeNull();
    outcomeTurns(1);

    $model = FakeModel::swap([Reply::withText('Odpověď se neposlala.')]);
    TradesmanTurns::run($scene);
    replayOutcome($scene, $card);
    TradesmanTurns::run($scene);
    $inputs = json_decode(Turns::inputsOf($model->prompts()[0]), true, flags: JSON_THROW_ON_ERROR);

    expect($model->prompts())->toHaveCount(1)
        ->and($inputs)->toHaveCount(1)
        ->and($inputs[0])->toMatchArray(['from' => 'failed_decision', 'body' => ''])
        ->and($inputs[0]['in_reply_to'])->toMatchArray(['failure_reason' => 'Testovací příkaz odmítnut.'])
        ->and($inputs[0]['outcome'])->toMatchArray(['answered_via' => 'card', 'result' => 'failed']);
    outcomeTurns(1);
});

it('karta bez tahu vyřízená kolegou: výsledek jen v jeho rozhovoru (#1819)', function () {
    $colleague = Proposals::tradesman($this->scene->company);

    Proposals::answer($this->scene->company, $colleague, looseCard($this->scene, ['fail' => true]), ['decision' => 'approve']);
    outcomeDrain();

    expect(Conversations::visible($this->scene->company, $colleague))->toBe(1)
        ->and(outcomeKinds($this->scene))->toBe([]);
    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->subjectType === 'conversation' && $job->subjectId === $colleague);
    outcomeTurns(1);
});

it('karta bez tahu stažená systémem do žádného rozhovoru nejde', function () {
    $withdrawn = app(DomainProposals::class)->withdraw(Actor::assistant($this->scene->company->id), looseCard($this->scene), (string) Str::uuid7());
    outcomeDrain();

    expect($withdrawn->ok())->toBeTrue()
        ->and(outcomeKinds($this->scene))->toBe([]);
    outcomeTurns(0);
});

it('karta bez tahu stažená členem firmy: záznam je v rozhovoru toho, kdo ji stáhl, bez tahu, podnět Hlídače vznikne jako dřív', function () {
    $card = looseCard($this->scene);

    outcomeCancel($this->scene, $card, $this->scene->workerId);

    expect(Proposals::load($this->scene->company, $card)->turn_id)->toBeNull();
    expectOutcomeWithoutTurn($this->scene);
    expect(outcomeCue($this->scene, $card))->not->toBeNull();
});

it('neprovedená karta druhu, který registr už nezná, tah nespustí (#1861)', function () {
    $card = looseCard($this->scene, ['fail' => true]);
    outcomeDecide($this->scene, $card, 'approve');
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $card)->update(['type' => 'retired_type']);

    $starts = CompanyContext::run($this->scene->company->id, fn () => app(CardConversation::class)->startsTurn(Proposals::load($this->scene->company, $card)));

    expect($starts)->toBeFalse();
});

it('neprovedená karta, na kterou odpověděla jeho zpráva: důvod nese jen výsledek od systému, jeho zpráva v historii ne (#1861)', function () {
    $scene = $this->scene;
    $card = looseCard($scene, ['fail' => true]);
    Conversations::append($scene->tradesman(), $scene->workerId, 'text_user', ['text' => 'Pošli to.'], $card);
    outcomeDecide($scene, $card, 'approve');

    $history = CompanyContext::run($scene->company->id, fn () => UserContext::run($scene->workerId, fn () => app(EntryDigest::class)->briefs(array_values(ConversationEntry::query()->orderBy('seq')->get()->all()), 'Europe/Prague')));
    $said = collect($history)->firstWhere('text', 'Pošli to.');

    expect(Proposals::load($scene->company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and($said['in_reply_to'])->toMatchArray(['question' => 'Poslat odpověď?'])->not->toHaveKey('failure_reason');
});
