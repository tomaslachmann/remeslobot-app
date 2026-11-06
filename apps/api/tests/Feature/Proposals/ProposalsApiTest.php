<?php

use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Proposals\ProposalStatus;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Contracts;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\People;
use Tests\Support\Proposals;

/*
 * Šev 1 (#170): návrhy parťáka přes API pro mobil. Odpověď jde doménou návrhů
 * (`Proposals::answer`), idempotenční klíč požadavku nese hlavička `Idempotency-Key`.
 */

const ANSWER_PATH = '/companies/{company}/proposals/{proposal}/answer';

beforeEach(function () {
    Proposals::registerTestModules();
    ['token' => $this->token, 'company' => $this->company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->userId = $user->id;
    $this->room = Proposals::room(Companies::find($this->company));
});

/**
 * Odpověď na návrh tak, jak ji posílá telefon; `$key` null hlavičku vynechá.
 *
 * @param  array<string, mixed>  $answer
 */
function proposalAnswer(mixed $test, string $proposal, array $answer, ?string $key, ?string $token = null, ?string $company = null): TestResponse
{
    $headers = $key === null ? [] : IdempotencyKey::header($key);

    return $test->withToken($token ?? $test->token)
        ->postJson('/api/companies/'.($company ?? $test->company)."/proposals/{$proposal}/answer", ['answer' => $answer], $headers);
}

/** Kolik příkazů odpovědi firma zapsala s daným výsledkem. */
function proposalAnswerInvocations(string $company, string $outcome): int
{
    return CompanyContext::run($company, fn () => DB::table('action_invocations')
        ->where('command_type', 'App\Domain\Proposals\Actions\AnswerProposal')->where('outcome', $outcome)->count());
}

it('řemeslník vidí čekající návrhy své firmy s obsahem, odpověďmi a časem vzniku', function () {
    $this->travelTo('2026-11-09 08:15:00');
    $question = Proposals::question(Companies::find($this->company), $this->room);
    $this->travelTo('2026-11-09 08:20:00');
    $approval = Proposals::approval(Companies::find($this->company), $this->room);
    $answered = Proposals::approval(Companies::find($this->company), $this->room);
    Proposals::answer(Companies::find($this->company), $this->userId, $answered, ['decision' => 'decline']);

    $list = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/proposals");

    $list->assertOk()->assertExactJson(['proposals' => [
        [
            'id' => $question, 'type' => 'question', 'status' => 'pending',
            'payload' => ['kind' => 'text', 'text' => 'Kdy můžeš k Novákům?', 'options' => ['zítra', 'v pátek']],
            'answer_options' => [['option' => 'zítra'], ['option' => 'v pátek']], 'free_text_field' => 'text',
            'requires_signature' => false, 'created_at' => '2026-11-09T08:15:00Z',
        ],
        [
            'id' => $approval, 'type' => 'approval', 'status' => 'pending',
            'payload' => ['text' => 'Poslat Novákovi odpověď?', 'command' => ['type' => 'test_command', 'input' => []]],
            'answer_options' => [['decision' => 'approve'], ['decision' => 'decline']], 'free_text_field' => null,
            'requires_signature' => false, 'created_at' => '2026-11-09T08:20:00Z',
        ],
    ]]);
    ApiContract::matches($list, 'GET', '/companies/{company}/proposals');
});

it('oznámení jde jen vzít na vědomí a schválení s nabídkou zrušení dál čeká', function () {
    $company = Companies::find($this->company);
    $notice = Proposals::id(Proposals::raise($company, 'notice', ['text' => 'Novák zaplatil.'], $this->room));
    $approval = Proposals::approval($company, $this->room);
    $this->travel(25)->hours();
    Proposals::followUp();

    $list = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/proposals")->assertOk();

    expect($list->json('proposals.*.id'))->toBe([$notice, $approval])
        ->and($list->json('proposals.0.answer_options'))->toBe([['acknowledged' => true]])
        ->and($list->json('proposals.1.status'))->toBe(ProposalStatus::CancelOffered->value);
    ApiContract::matches($list, 'GET', '/companies/{company}/proposals');
});

it('návrhy cizí firmy řemeslník nevidí ani na ně neodpoví (404)', function () {
    ['company' => $foreign] = CompanyDetailsApi::owner($this);
    $foreignQuestion = Proposals::question(Companies::find($foreign), Proposals::room(Companies::find($foreign)));
    $own = Proposals::question(Companies::find($this->company), $this->room);

    $this->withToken($this->token)->getJson("/api/companies/{$foreign}/proposals")->assertNotFound();
    $this->withToken($this->token)->getJson("/api/companies/{$this->company}/proposals")->assertOk()
        ->assertJsonPath('proposals.*.id', [$own]);
    $wrongCompany = proposalAnswer($this, $foreignQuestion, ['option' => 'zítra'], (string) Str::uuid7());
    proposalAnswer($this, $foreignQuestion, ['option' => 'zítra'], (string) Str::uuid7(), company: $foreign)->assertNotFound();

    $wrongCompany->assertNotFound();
    ApiContract::matches($wrongCompany, 'POST', ANSWER_PATH);
    expect(Proposals::load(Companies::find($foreign), $foreignQuestion)->status)->toBe(ProposalStatus::Pending)
        ->and(Proposals::load(Companies::find($foreign), $foreignQuestion)->answered_by)->toBeNull();
});

it('odpověď přes API rozhodne návrh doménou návrhů', function () {
    $question = Proposals::question(Companies::find($this->company), $this->room);

    $answered = proposalAnswer($this, $question, ['option' => 'v pátek'], (string) Str::uuid7());

    $answered->assertOk()->assertExactJson(['proposal_id' => $question, 'status' => 'answered']);
    ApiContract::matches($answered, 'POST', ANSWER_PATH);
    $proposal = Proposals::load(Companies::find($this->company), $question);
    expect($proposal->status)->toBe(ProposalStatus::Answered)
        ->and($proposal->answer)->toBe(['option' => 'v pátek'])
        ->and($proposal->answered_by)->toBe($this->userId)
        ->and(array_column(People::events(Companies::find($this->company), 'proposal.answered'), 'payload'))->toBe([['answered_by' => $this->userId]]);
    $this->withToken($this->token)->getJson("/api/companies/{$this->company}/proposals")->assertExactJson(['proposals' => []]);
});

it('opakování se stejným klíčem po výpadku nerozhodne podruhé a vrátí stejný výsledek', function () {
    $question = Proposals::question(Companies::find($this->company), $this->room);
    $key = (string) Str::uuid7();

    // ID návrhu i klíč se porovnávají bez ohledu na velikost písmen.
    $first = proposalAnswer($this, strtoupper($question), ['option' => 'zítra'], $key)->assertOk();
    // Telefon odpověď nedostal a pošle týž požadavek znovu, s klíčem velkými a ID malými písmeny.
    $retry = proposalAnswer($this, $question, ['option' => 'zítra'], strtoupper($key));

    $retry->assertOk()->assertExactJson($first->json());
    expect(People::events(Companies::find($this->company), 'proposal.answered'))->toHaveCount(1)
        ->and(proposalAnswerInvocations($this->company, 'ok'))->toBe(1)
        ->and(Proposals::load(Companies::find($this->company), $question)->version)->toBe(2);
});

it('druhý telefon s vlastním klíčem dostane „už vyřízeno“, ne chybu', function () {
    ['token' => $colleagueToken, 'user' => $colleague] = CompanyDetailsApi::owner($this);
    Companies::addMember(Companies::find($this->company), $colleague, 'member');
    $approval = Proposals::approval(Companies::find($this->company), $this->room);

    proposalAnswer($this, $approval, ['decision' => 'approve'], (string) Str::uuid7())->assertOk();
    $late = proposalAnswer($this, $approval, ['decision' => 'decline'], (string) Str::uuid7(), $colleagueToken);

    $late->assertUnprocessable()->assertExactJson(['code' => 'already_decided', 'message' => 'Už vyřízeno.']);
    ApiContract::matches($late, 'POST', ANSWER_PATH);
    $proposal = Proposals::load(Companies::find($this->company), $approval);
    expect($proposal->answer)->toBe(['decision' => 'approve'])
        ->and($proposal->answered_by)->toBe($this->userId)
        ->and(People::events(Companies::find($this->company), 'proposal.answered'))->toHaveCount(1);
});

it('peněžní návrh přes tento endpoint bez podpisu schválit nejde, odmítnout ano', function () {
    $company = Companies::find($this->company);
    $money = Proposals::approval($company, $this->room, ['type' => 'test_money', 'input' => []]);
    $other = Proposals::approval($company, $this->room, ['type' => 'test_money', 'input' => []]);
    $this->withToken($this->token)->getJson("/api/companies/{$this->company}/proposals")
        ->assertJsonPath('proposals.0.requires_signature', true);

    $approved = proposalAnswer($this, $money, ['decision' => 'approve'], (string) Str::uuid7());
    $declined = proposalAnswer($this, $other, ['decision' => 'decline'], (string) Str::uuid7());

    $approved->assertUnprocessable()->assertExactJson(['code' => 'signature_required', 'message' => 'Souhlas s tímto návrhem musí podepsat zařízení.']);
    ApiContract::matches($approved, 'POST', ANSWER_PATH);
    $declined->assertOk();
    expect(Proposals::load($company, $money)->status)->toBe(ProposalStatus::Pending)
        ->and(Proposals::load($company, $money)->signature)->toBeNull()
        ->and(Proposals::load($company, $other)->answer)->toBe(['decision' => 'decline']);
});

it('odpověď, kterou návrh nenabízí, je odmítnutí a návrh dál čeká', function () {
    $question = Proposals::question(Companies::find($this->company), $this->room);

    $invalid = proposalAnswer($this, $question, ['option' => 'v sobotu'], (string) Str::uuid7());

    $invalid->assertUnprocessable()->assertJsonPath('code', 'invalid_answer');
    ApiContract::matches($invalid, 'POST', ANSWER_PATH);
    expect(Proposals::load(Companies::find($this->company), $question)->status)->toBe(ProposalStatus::Pending);
});

it('odpověď bez platného klíče požadavku odmítne česky a nic nerozhodne', function (?string $key) {
    $question = Proposals::question(Companies::find($this->company), $this->room);

    $missing = proposalAnswer($this, $question, ['option' => 'zítra'], $key);

    $missing->assertUnprocessable()->assertJsonPath('errors.Idempotency-Key.0', fn (string $message) => str_contains($message, 'klíč požadavku'));
    ApiContract::matches($missing, 'POST', ANSWER_PATH);
    expect(Proposals::load(Companies::find($this->company), $question)->status)->toBe(ProposalStatus::Pending)
        ->and(proposalAnswerInvocations($this->company, 'ok'))->toBe(0);
})->with([
    'bez hlavičky' => [null],
    'není UUID' => ['klic-1'],
    'UUID jiné verze než 7' => [(string) Str::uuid()],
]);

it('stejný klíč s jinou odpovědí je odmítnutí, ne chyba serveru, a první odpověď platí', function () {
    $question = Proposals::question(Companies::find($this->company), $this->room);
    $other = Proposals::question(Companies::find($this->company), Proposals::room(Companies::find($this->company), '+420777000111'));
    $key = (string) Str::uuid7();
    proposalAnswer($this, $question, ['option' => 'zítra'], $key)->assertOk();
    // Skutečné hlášení: falešný handler výjimek by ji zapsal ještě před převodem na odmítnutí.
    Log::spy();

    $changed = proposalAnswer($this, $question, ['option' => 'v pátek'], $key);
    $elsewhere = proposalAnswer($this, $other, ['option' => 'zítra'], $key);

    $changed->assertUnprocessable()->assertExactJson([
        'code' => 'idempotency_key_reused', 'message' => 'Aplikace poslala jiný požadavek se stejným klíčem. Zkus to znovu.',
    ]);
    ApiContract::matches($changed, 'POST', ANSWER_PATH);
    $elsewhere->assertUnprocessable()->assertJsonPath('code', 'idempotency_key_reused');
    Log::shouldNotHaveReceived('error');
    expect(Proposals::load(Companies::find($this->company), $question)->answer)->toBe(['option' => 'zítra'])
        ->and(Proposals::load(Companies::find($this->company), $other)->status)->toBe(ProposalStatus::Pending);
});

it('kolize klíče, který odvodil server, mimo middleware idempotent zůstává chybou 500 a hlásí se', function () {
    $company = Companies::find($this->company);
    Proposals::raise($company, 'notice', ['text' => 'Novák zaplatil.'], $this->room, key: 'server-key');
    Route::post('/api/test-server-key-conflict', fn () => Proposals::raise($company, 'notice', ['text' => 'Horák zaplatil.'], $this->room, key: 'server-key'));
    Log::spy();

    $this->postJson('/api/test-server-key-conflict', [], IdempotencyKey::header())->assertStatus(500);

    Log::shouldHaveReceived('error')->withArgs(fn (mixed ...$args) => is_array($args[1] ?? null)
        && ($args[1]['exception'] ?? null) instanceof IdempotencyKeyConflict)->once();
});

it('kontrakt nabízí ve výpisu právě stavy otevřených návrhů', function () {
    $document = json_decode(Contracts::read('openapi.json'), true);

    expect($document['components']['schemas']['OpenProposalResource']['properties']['status']['enum'])
        ->toBe(array_map(fn (ProposalStatus $status) => $status->value, ProposalStatus::open()));
});
