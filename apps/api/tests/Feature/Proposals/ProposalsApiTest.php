<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Proposals\Actions\ConfirmCancel;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\ProposalStatus;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\Appointments;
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

const CONFIRM_CANCEL_PATH = '/companies/{company}/proposals/{proposal}/confirm-cancel';

beforeEach(function () {
    $this->travelTo('2026-11-09 08:15:00');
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
    $turn = fn (string $id) => Proposals::load(Companies::find($this->company), $id)->turn_id;
    $customer = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/rooms/{$this->room}")->assertOk()->json('person');

    $list->assertOk()->assertExactJson(['proposals' => [
        [
            'id' => $question, 'type' => 'question', 'status' => 'pending', 'room_id' => $this->room, 'customer' => $customer, 'turn_id' => $turn($question),
            'payload' => ['kind' => 'text', 'text' => 'Kdy můžeš k Novákům?', 'options' => ['zítra', 'v pátek']],
            'appointments' => [],
            'answer_options' => [['option' => 'zítra'], ['option' => 'v pátek']], 'free_text_field' => 'text',
            'requires_signature' => false, 'created_at' => '2026-11-09T08:15:00Z',
        ],
        [
            'id' => $approval, 'type' => 'approval', 'status' => 'pending', 'room_id' => $this->room, 'customer' => $customer, 'turn_id' => $turn($approval),
            'payload' => ['text' => 'Poslat Novákovi odpověď?', 'command' => ['type' => 'test_command', 'input' => []]],
            'appointments' => [],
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
        ->assertJsonPath('proposals.*.id', [$own])
        // Tah cizího návrhu se neprozradí ani přes `turn_id` (#651).
        ->assertJsonPath('proposals.*.turn_id', [Proposals::load(Companies::find($this->company), $own)->turn_id]);
    $wrongCompany = proposalAnswer($this, $foreignQuestion, ['option' => 'zítra'], (string) Str::uuid7());
    proposalAnswer($this, $foreignQuestion, ['option' => 'zítra'], (string) Str::uuid7(), company: $foreign)->assertNotFound();

    $wrongCompany->assertNotFound();
    ApiContract::matches($wrongCompany, 'POST', ANSWER_PATH);
    expect(Proposals::load(Companies::find($foreign), $foreignQuestion)->status)->toBe(ProposalStatus::Pending)
        ->and(Proposals::load(Companies::find($foreign), $foreignQuestion)->answered_by)->toBeNull();
});

it('návrh nese tah, ve kterém vznikl; mimo tah je `turn_id` null (#651)', function () {
    $company = Companies::find($this->company);
    $inTurn = Proposals::make('notice', ['text' => 'Novák zaplatil.'], $this->room);
    Proposals::send($company, $inTurn);
    $this->travel(1)->minutes();
    $outside = Proposals::id(Proposals::send($company, new RaiseProposal(
        type: 'notice', subjectType: 'room', subjectId: $this->room, payload: ['text' => 'Mimo tah.'], idempotencyKey: (string) Str::uuid7(),
    )));

    $list = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/proposals")->assertOk();

    expect($list->json('proposals.*.turn_id'))->toBe([$inTurn->turnId, null])
        ->and($list->json('proposals.1.id'))->toBe($outside)
        // `json()` dá null i u chybějícího klíče a kontrakt pole nevyžaduje: klíč ověřuje až tohle.
        ->and($list->json('proposals.1'))->toHaveKey('turn_id', null);
    ApiContract::matches($list, 'GET', '/companies/{company}/proposals');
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

it('nový klíč po ztracené odpovědi vrátí původní volbu otázky a vlastní slova neprozradí', function (array $first, string $next) {
    $question = Proposals::question(Companies::find($this->company), $this->room);
    proposalAnswer($this, $question, $first, (string) Str::uuid7())->assertOk();

    $late = proposalAnswer($this, $question, ['option' => $next], (string) Str::uuid7())->assertUnprocessable();
    $late->assertExactJson([
        'code' => 'already_decided',
        'message' => 'Už vyřízeno.',
        ...(isset($first['option']) ? ['decided_option' => $first['option']] : []),
    ]);
    ApiContract::matches($late, 'POST', ANSWER_PATH);
    expect(Proposals::load(Companies::find($this->company), $question)->answer)->toBe($first);
})->with([
    'první možnost' => [['option' => 'zítra'], 'v pátek'],
    'druhá možnost' => [['option' => 'v pátek'], 'zítra'],
    'vlastní slova' => [['text' => 'Zavolám mu sám.'], 'zítra'],
]);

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

    $approved->assertUnprocessable()->assertExactJson(['code' => 'signature_required', 'message' => 'Tohle musíš potvrdit Face ID nebo kódem telefonu.']);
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

it('kontrakt rozlišuje návrhy podle typu a uvádí otevřené stavy a „vzato na vědomí“ u oznámení', function () {
    $document = json_decode(Contracts::read('openapi.json'), true);
    $schemas = $document['components']['schemas'];
    $types = $schemas['OpenProposal']['discriminator']['mapping'];

    expect(array_keys($types))->toEqualCanonicalizing(['notice', 'question', 'approval']);
    expect($schemas['OpenProposalBase']['properties']['status']['enum'])->toBe(array_column([...ProposalStatus::open(), ProposalStatus::Answered], 'value'));
    foreach ($types as $type => $ref) {
        $schema = $schemas[basename($ref)];
        expect($schema['allOf'][0]['$ref'])->toBe('#/components/schemas/OpenProposalBase')
            ->and($schema['allOf'][1]['properties']['type']['enum'])->toBe([$type])
            ->and($schema['unevaluatedProperties'])->toBeFalse();
    }
});

function confirmProposalCancel(mixed $test, string $proposal, ?string $key): TestResponse
{
    return $test->withToken($test->token)->postJson(
        "/api/companies/{$test->company}/proposals/{$proposal}/confirm-cancel",
        [],
        $key === null ? [] : IdempotencyKey::header($key),
    );
}

it('potvrdí zrušení nabídnutého návrhu a se stejným klíčem vrátí původní výsledek', function () {
    $company = Companies::find($this->company);
    $id = Proposals::approval($company, $this->room);
    $this->travel(25)->hours();
    Proposals::followUp();
    $offered = Proposals::load($company, $id);
    expect($offered->status)->toBe(ProposalStatus::CancelOffered);

    $missingKey = confirmProposalCancel($this, $id, null)->assertUnprocessable()->assertJsonStructure(['errors' => ['Idempotency-Key']]);
    ApiContract::matches($missingKey, 'POST', CONFIRM_CANCEL_PATH);
    expect(Proposals::load($company, $id)->status)->toBe(ProposalStatus::CancelOffered);

    $key = (string) Str::uuid7();
    $first = confirmProposalCancel($this, $id, $key)->assertOk()->assertExactJson(['proposal_id' => $id, 'status' => 'withdrawn']);
    ApiContract::matches($first, 'POST', CONFIRM_CANCEL_PATH);
    confirmProposalCancel($this, $id, $key)->assertOk()->assertExactJson($first->json());

    $withdrawn = Proposals::load($company, $id);
    expect($withdrawn->status)->toBe(ProposalStatus::Withdrawn)
        ->and($withdrawn->version)->toBe($offered->version + 1)
        ->and(People::events($company, 'proposal.withdrawn'))->toHaveCount(1);
    $invocations = CompanyContext::run($this->company, fn () => DB::table('action_invocations')
        ->where('command_type', ConfirmCancel::class)->where('outcome', 'ok')->count());
    expect($invocations)->toBe(1);

    $late = confirmProposalCancel($this, $id, (string) Str::uuid7())->assertUnprocessable()->assertJsonPath('code', 'already_decided');
    ApiContract::matches($late, 'POST', CONFIRM_CANCEL_PATH);
});

it('odmítne zrušení čekajícího návrhu bez změny jeho stavu', function () {
    $company = Companies::find($this->company);
    $id = Proposals::approval($company, $this->room);
    $before = Proposals::load($company, $id);

    $pending = confirmProposalCancel($this, $id, (string) Str::uuid7())->assertUnprocessable()->assertJsonPath('code', 'withdraw_not_allowed');

    ApiContract::matches($pending, 'POST', CONFIRM_CANCEL_PATH);
    expect(Proposals::load($company, $id)->getAttributes())->toBe($before->getAttributes());
});

it('potvrzení zrušení cizího návrhu vrátí 404 a návrh zůstane otevřený', function () {
    ['company' => $foreign] = CompanyDetailsApi::owner($this);
    $company = Companies::find($foreign);
    $id = Proposals::approval($company, Proposals::room($company));
    $this->travel(25)->hours();
    Proposals::followUp();

    $response = confirmProposalCancel($this, $id, (string) Str::uuid7())->assertNotFound();

    ApiContract::matches($response, 'POST', CONFIRM_CANCEL_PATH);
    expect(Proposals::load($company, $id)->status)->toBe(ProposalStatus::CancelOffered);
});

it('vrací uložený payload ve tvaru pro daný druh a room_id místnosti zákazníka', function (string $type, array $payload, string $subject) {
    $company = Companies::find($this->company);
    $subjectId = match ($subject) {
        'room' => $this->room,
        'appointment' => (function () use ($company) {
            $scene = Appointments::scene($company);

            return $scene->held($scene->tradesman(), Appointments::slot('2026-11-10 10:00'));
        })(),
        default => $this->userId,
    };
    $id = Proposals::id(Proposals::raise($company, $type, $payload, $subjectId, subjectType: $subject));

    $list = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/proposals")->assertOk();

    $list->assertJsonPath('proposals.0.id', $id)->assertJsonPath('proposals.0.type', $type)
        ->assertJsonPath('proposals.0.room_id', $subject === 'conversation' ? null : $this->room);
    expect($list->json('proposals.0.payload'))->toEqual($payload);
    ApiContract::matches($list, 'GET', '/companies/{company}/proposals');
})->with([
    'notice bez místnosti' => ['notice', ['text' => 'Hotovo.'], 'conversation'],
    'otázka k termínu vede do místnosti zákazníka' => ['question', ['kind' => 'text', 'text' => 'Platí termín?'], 'appointment'],
    'approval bez textu' => ['approval', ['command' => ['type' => 'test_command', 'input' => ['fail' => true]]], 'room'],
    'question text bez možností' => ['question', ['kind' => 'text', 'text' => 'Kdy můžeš?'], 'room'],
    'customer_note' => ['question', ['kind' => 'customer_note', 'text' => 'Poznámka.'], 'room'],
    'weekend_reminders' => ['question', ['kind' => 'weekend_reminders'], 'room'],
    'initiated_limit' => ['question', ['kind' => 'initiated_limit', 'local_date' => '2026-11-09', 'limit' => 3], 'room'],
    'handoff' => ['question', [
        'kind' => 'handoff', 'reason' => 'not_started', 'after_input_id' => null, 'last_input_id' => '00000000-0000-4000-8000-000000000001',
        'pending_tools' => [['reply_seq' => 1, 'tool_index' => 0, 'tool_name' => 'get_day_schedule']], 'customer_notified' => false,
    ], 'conversation'],
    'appointment_request' => ['question', [
        'kind' => 'appointment_request', 'appointment_id' => '00000000-0000-4000-8000-000000000001', 'version' => 1,
    ], 'room'],
    'appointment_unconfirmed' => ['question', [
        'kind' => 'appointment_unconfirmed', 'appointment_id' => '00000000-0000-4000-8000-000000000001', 'version' => 1,
    ], 'room'],
    'collision_resolution' => ['question', Proposals::collisionResolution('00000000-0000-4000-8000-000000000001', '00000000-0000-4000-8000-000000000002'), 'room'],
]);

it('po nahrazení čekající otázky odpověď odmítne s odkazem na nástupce', function () {
    $company = Companies::find($this->company);
    $prior = Proposals::question($company, $this->room);
    $result = app(App\Domain\Proposals\Proposals::class)->supersede(
        Actor::assistant($company->id),
        $prior,
        Proposals::make('question', ['kind' => 'text', 'text' => 'Odvezeš starý kotel Junkers?'], $this->room),
    );
    $successor = Proposals::id($result);

    $late = proposalAnswer($this, $prior, ['option' => 'zítra'], (string) Str::uuid7())->assertUnprocessable()
        ->assertExactJson(['code' => 'already_decided', 'message' => 'Už vyřízeno.', 'successor_id' => $successor]);
    ApiContract::matches($late, 'POST', ANSWER_PATH);
    expect(Proposals::load($company, $successor)->answer)->toBeNull();
});
