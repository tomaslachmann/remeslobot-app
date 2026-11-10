<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Subjects\DrawerSearch\DrawerSearchTurnSubject;
use App\Domain\Assistant\Tools\AnswerSearch\AnswerSearchTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\TurnFailed;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\Assistant\DrawerSearches;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\People;

/*
 * Šev 1 (#848): hledání ze Šuplíku přes API. Řemeslník se z lišty zeptá Báry, aplikace čte, kde
 * Bára hledá, a dostane její větu se záznamy pod ní. Hledání vidí jen ten, kdo se ptal, a jeden
 * stisk založí jedno hledání a jeden tah. Model je fake; jak dobře Bára hledá, měří eval.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-11-09 10:00:00');
    Queue::fake();
    ['token' => $this->token, 'company' => $this->company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->userId = $user->id;
});

/** Otázka z lišty v Šuplíku tak, jak ji posílá telefon. */
function drawerSearchStart(mixed $test, array $body, ?string $key = null, ?string $token = null, ?string $company = null): TestResponse
{
    return $test->withToken($token ?? $test->token)
        ->postJson('/api/companies/'.($company ?? $test->company).'/drawer/searches', $body, IdempotencyKey::header($key));
}

/** Čtení stavu hledání. */
function drawerSearchRead(mixed $test, string $search, ?string $token = null, ?string $company = null): TestResponse
{
    return $test->withToken($token ?? $test->token)->getJson('/api/companies/'.($company ?? $test->company)."/drawer/searches/{$search}");
}

/** Jeden běh tahu nad hledáním toho, kdo se ptal, jak ho pouští job. */
function drawerSearchTurn(mixed $test): bool
{
    return app(AssistantTurns::class)->run($test->company, DrawerSearchTurnSubject::NAME, $test->userId, AssistantMode::DrawerSearch);
}

function drawerSearchRows(): int
{
    return DB::connection(Connections::OWNER)->table('drawer_searches')->count();
}

it('otázka z přihrádky Lidé: hledání vznikne, Bára hledá a po tahu má řemeslník její větu a záznam pod ní', function () {
    $person = People::create(Companies::find($this->company), 'Jana Horáková', '+420777000111');

    $started = drawerSearchStart($this, ['question' => 'Mám v lidech Horákovou?', 'section' => 'people'])->assertOk();
    $id = $started->json('id');
    $waiting = drawerSearchRead($this, $id)->assertOk();

    FakeModel::swap([
        Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Horáková', 'kinds' => ['people']], text: 'Kouknu se do lidí.', id: 'call_search'),
        Reply::withToolCall(AnswerSearchTool::NAME, ['text' => 'Máš, je to Jana Horáková.', 'refs' => ["people/{$person}"]], id: 'call_answer'),
    ]);
    $pending = drawerSearchTurn($this);
    $answered = drawerSearchRead($this, $id)->assertOk();
    $listed = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer/records?kind=people")->assertOk();

    ApiContract::matches($started, 'POST', '/companies/{company}/drawer/searches');
    ApiContract::matches($waiting, 'GET', '/companies/{company}/drawer/searches/{search}');
    ApiContract::matches($answered, 'GET', '/companies/{company}/drawer/searches/{search}');
    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => [$job->companyId, $job->subjectType, $job->subjectId, $job->mode] === [$this->company, DrawerSearchTurnSubject::NAME, $this->userId, AssistantMode::DrawerSearch]);

    expect(Str::isUuid($id))->toBeTrue()
        // Úvodní „Hledám v Lidech…“ skládá aplikace: dokud Bára nic neřekla, text stavu není.
        ->and($started->json())->toBe(['id' => $id, 'question' => 'Mám v lidech Horákovou?', 'section' => 'people', 'state' => 'searching', 'status_text' => null, 'answer' => null])
        ->and($waiting->json())->toBe($started->json())
        ->and($pending)->toBeFalse()
        ->and($answered->json('state'))->toBe('done')
        ->and($answered->json('status_text'))->toBe('Kouknu se do lidí.')
        ->and($answered->json('answer.sentence'))->toBe('Máš, je to Jana Horáková.')
        ->and($answered->json('answer.records'))->toHaveCount(1)
        ->and($answered->json('answer.records.0'))->toMatchArray(['address' => "people/{$person}", 'kind' => 'people', 'title' => 'Jana Horáková', 'status' => null])
        // Řádek pod větou je tentýž řádek, jaký dává výpis přihrádky.
        ->and($answered->json('answer.records.0'))->toBe($listed->json('items.0'))
        ->and(array_keys($answered->json('answer.records.0')))->toBe(['address', 'kind', 'title', 'subtitle', 'date', 'status', 'initial', 'origin']);
});

it('otázka z celého šuplíku přihrádku nemá; přihrádku mimo registr a prázdnou otázku API odmítne česky', function () {
    $whole = drawerSearchStart($this, ['question' => 'Kde je ta faktura za bazén?'])->assertOk();
    $explicit = drawerSearchStart($this, ['question' => 'A za saunu?', 'section' => null])->assertOk();
    $unknown = drawerSearchStart($this, ['question' => 'Kde je ta faktura?', 'section' => 'attic'])->assertUnprocessable();
    $empty = drawerSearchStart($this, ['question' => '', 'section' => 'people'])->assertUnprocessable();

    expect([$whole->json('section'), $explicit->json('section')])->toBe([null, null])
        ->and($unknown->json('errors.section.0'))->toContain('přihrádka')
        ->and($empty->json('errors.question.0'))->toContain('otázka')
        ->and(drawerSearchRows())->toBe(2);
});

it('jeden stisk je jedno hledání a jeden tah: opakování se stejným klíčem vrátí totéž a bez klíče se nezapíše nic', function () {
    $key = (string) Str::uuid7();

    $first = drawerSearchStart($this, ['question' => 'Kdy jsem byl u Nováka?', 'section' => 'days'], $key)->assertOk();
    $again = drawerSearchStart($this, ['question' => 'Kdy jsem byl u Nováka?', 'section' => 'days'], $key)->assertOk();
    $keyless = $this->withToken($this->token)->postJson("/api/companies/{$this->company}/drawer/searches", ['question' => 'Kdy jsem byl u Nováka?'])->assertUnprocessable();

    Queue::assertPushed(RunAssistantTurn::class, 1);
    FakeModel::swap([Reply::withText('Naposledy v září.')]);
    $pending = drawerSearchTurn($this);

    // Opakování po odpovědi (telefon o první odpověď přišel) vrátí hledání, jak je na tom teď.
    $late = drawerSearchStart($this, ['question' => 'Kdy jsem byl u Nováka?', 'section' => 'days'], $key)->assertOk();
    ApiContract::matches($late, 'POST', '/companies/{company}/drawer/searches');

    expect($again->json())->toBe($first->json())
        ->and($keyless->json('errors'))->toHaveKey('Idempotency-Key')
        ->and($pending)->toBeFalse()
        ->and([$late->json('id'), $late->json('state'), $late->json('answer')])->toBe([$first->json('id'), 'done', ['sentence' => 'Naposledy v září.', 'records' => []]])
        ->and(drawerSearchRows())->toBe(1)
        ->and(Turns::all(Companies::find($this->company)))->toHaveCount(1);
    Queue::assertPushed(RunAssistantTurn::class, 1);
});

it('hledání vidí jen ten, kdo se ptal: jiná firma i kolega z téže firmy dostanou 404', function () {
    $id = drawerSearchStart($this, ['question' => 'Co si o mně pamatuješ?'])->assertOk()->json('id');
    $other = CompanyDetailsApi::owner($this);

    // Firma B: přes vlastní firmu cizí hledání nenajde, do firmy A nesmí vůbec.
    $viaOwn = drawerSearchRead($this, $id, $other['token'], $other['company']);
    $viaForeign = drawerSearchRead($this, $id, $other['token']);
    $foreignStart = drawerSearchStart($this, ['question' => 'Kdo je Novák?'], token: $other['token']);

    // Kolega: po přijetí do firmy A je jejím členem, hledání ale patří jen tomu, kdo se ptal.
    Companies::addMember(Companies::find($this->company), $other['user']);
    $colleague = drawerSearchRead($this, $id, $other['token']);
    $own = drawerSearchRead($this, $id);

    expect([$viaOwn->status(), $viaForeign->status(), $foreignStart->status(), $colleague->status(), $own->status()])->toBe([404, 404, 404, 404, 200])
        ->and(drawerSearchRead($this, (string) Str::uuid7())->status())->toBe(404)
        ->and(drawerSearchRows())->toBe(1);
});

it('tah, který skončil bez zápisu, nenechá řemeslníka čekat: čtení mu dá větu, ať to zkusí říct jinak', function () {
    $id = drawerSearchStart($this, ['question' => 'Kde je ta faktura za bazén?'])->assertOk()->json('id');
    FakeModel::swap([fn () => throw new RuntimeException('model spadl')]);
    expect(fn () => drawerSearchTurn($this))->toThrow(TurnFailed::class);
    $company = Companies::find($this->company);
    app(AssistantTurns::class)->lastResort($this->company, DrawerSearchTurnSubject::NAME, $this->userId, AssistantMode::DrawerSearch, Turns::all($company)[0]->id, 1, FallbackReason::RetriesExhausted);

    $read = drawerSearchRead($this, $id)->assertOk();

    ApiContract::matches($read, 'GET', '/companies/{company}/drawer/searches/{search}');
    expect($read->json('state'))->toBe('failed')
        ->and($read->json('answer'))->toBe(['sentence' => DrawerSearches::FALLBACK, 'records' => []]);
});
