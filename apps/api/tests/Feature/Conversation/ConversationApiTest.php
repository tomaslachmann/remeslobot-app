<?php

use App\Domain\Actions\Actor;
use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\StepKind;
use App\Domain\Steps\Steps;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Conversations;
use Tests\Support\Proposals;

/*
 * Šev 1 (#218): rozhovor řemeslníka s parťákem přes API pro mobil. Bez modelu: odpověď parťáka
 * (tah v režimu `tradesman`) přinese #219, tady ji zapisuje harness tak, jak ji zapíše tah.
 */

beforeEach(function () {
    $this->travelTo('2026-11-09 08:15:00');
    ['token' => $this->token, 'company' => $this->company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->userId = $user->id;
});

function conversationMessage(mixed $test, string $entry, string $text): TestResponse
{
    return $test->withToken($test->token)->putJson("/api/companies/{$test->company}/conversation/messages/{$entry}", ['text' => $text]);
}

it('řemeslník napíše parťákovi a zpráva je v dnešním dni rozhovoru', function () {
    $entry = (string) Str::uuid7();

    $sent = conversationMessage($this, $entry, 'Faktura pro Horákovou, hodina a půl.');

    $sent->assertOk()->assertExactJson([
        'id' => $entry, 'kind' => 'text_user', 'author' => 'tradesman', 'seq' => 1, 'date' => '2026-11-09',
        'created_at' => $sent->json('created_at'), 'text' => 'Faktura pro Horákovou, hodina a půl.', 'block' => null,
        'proposal_id' => null, 'step_id' => null, 'turn_id' => null, 'thinking' => null,
    ]);
    ApiContract::matches($sent, 'PUT', '/companies/{company}/conversation/messages/{entry}');

    $day = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/conversation/day");
    $day->assertOk()->assertJsonPath('date', '2026-11-09')->assertJsonCount(1, 'entries')->assertJsonPath('entries.0.id', $entry);
    ApiContract::matches($day, 'GET', '/companies/{company}/conversation/day');
    expect(Conversations::events($this->company))->toEqual([['type' => 'conversation_entry.added', 'payload' => [
        'kind' => 'text_user', 'user_id' => $this->userId, 'seq' => 1, 'proposal_id' => null, 'step_id' => null, 'turn_id' => null,
    ]]])->and(Conversations::events($this->company))->toContainNoPersonalData(['Horákovou']);
});

it('opakovaný požadavek se stejným ID vrátí tentýž záznam; stejné ID s jiným textem je odmítnutí', function () {
    $entry = (string) Str::uuid7();
    $first = conversationMessage($this, $entry, 'Zavolej Novákovi.')->assertOk();

    conversationMessage($this, $entry, 'Zavolej Novákovi.')->assertOk()->assertJsonPath('id', $entry)->assertJsonPath('seq', $first->json('seq'))
        ->assertJsonPath('created_at', $first->json('created_at'));
    $taken = conversationMessage($this, $entry, 'Zavolej Horákové.');

    $taken->assertStatus(422)->assertExactJson(['code' => 'entry_id_taken', 'message' => 'Záznam s tímto ID už existuje.']);
    ApiContract::matches($taken, 'PUT', '/companies/{company}/conversation/messages/{entry}');
    expect(Conversations::visible(Companies::find($this->company), $this->userId))->toBe(1)
        ->and(Conversations::events($this->company))->toHaveCount(1);
});

it('den rozhovoru je den firmy: po půlnoci v Praze je nový den, i když v UTC ještě ne', function () {
    conversationMessage($this, (string) Str::uuid7(), 'Ráno k Novákům.')->assertOk();
    $this->travelTo('2026-11-09 23:30:00');
    $late = conversationMessage($this, (string) Str::uuid7(), 'Zítra lepidlo.')->assertOk();

    expect($late->json('date'))->toBe('2026-11-10')->and($late->json('seq'))->toBe(2);
    $this->withToken($this->token)->getJson("/api/companies/{$this->company}/conversation/day")->assertJsonPath('date', '2026-11-10')
        ->assertJsonCount(1, 'entries')->assertJsonPath('entries.0.text', 'Zítra lepidlo.');
    $this->withToken($this->token)->getJson("/api/companies/{$this->company}/conversation/day?date=2026-11-09")
        ->assertJsonPath('date', '2026-11-09')->assertJsonCount(1, 'entries')->assertJsonPath('entries.0.text', 'Ráno k Novákům.');
    $this->withToken($this->token)->getJson("/api/companies/{$this->company}/conversation/day?date=2026-10-01")
        ->assertOk()->assertExactJson(['date' => '2026-10-01', 'entries' => [], 'previous_day' => null, 'changes' => null, 'absence' => null, 'superseded_proposals' => [], 'decided_proposals' => []]);
});

it('záznamy parťáka: text, blok, návrh a krok mají v aplikaci svá pole', function () {
    $company = Companies::find($this->company);
    $proposal = Proposals::question($company, Proposals::room($company));
    $step = app(Steps::class)->record(Actor::system($company->id), new RecordStep(StepKind::Did), 'step:1')->data['step_id'];
    conversationMessage($this, (string) Str::uuid7(), 'Co dnes?')->assertOk();
    Conversations::assistantText($company, $this->userId, 'Dnes Novákovi.');
    Conversations::append(Actor::assistantFor($company->id, $this->userId), $this->userId, 'block', Conversations::block());
    Conversations::append(Actor::assistantFor($company->id, $this->userId), $this->userId, 'proposal_ref', [], proposalId: $proposal);
    Conversations::append(Actor::system($company->id), $this->userId, 'step_ref', [], stepId: $step);

    $day = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/conversation/day");

    $day->assertOk();
    // Sloty jsou objekt JSON: pořadí klíčů po uložení do jsonb neplatí, porovnává se seřazený blok.
    $block = fn (?array $block) => $block === null ? null : ['type' => $block['type'], 'slots' => Arr::sortRecursive($block['slots'])];
    expect(array_map(fn (array $entry) => [$entry['seq'], $entry['kind'], $entry['author'], $entry['text'], $block($entry['block']), $entry['proposal_id'], $entry['step_id']], $day->json('entries')))->toBe([
        [1, 'text_user', 'tradesman', 'Co dnes?', null, null, null],
        [2, 'text_assistant', 'assistant', 'Dnes Novákovi.', null, null, null],
        [3, 'block', 'assistant', null, $block(Conversations::block()), null, null],
        [4, 'proposal_ref', 'assistant', null, null, $proposal, null],
        [5, 'step_ref', 'assistant', null, null, null, $step],
    ]);
    ApiContract::matches($day, 'GET', '/companies/{company}/conversation/day');
});

it('dočtení po kurzoru vrátí, co přibylo, napříč dny a po stránkách', function () {
    foreach (['první', 'druhá'] as $text) {
        conversationMessage($this, (string) Str::uuid7(), $text)->assertOk();
    }
    $this->travelTo('2026-11-10 07:00:00');
    Conversations::assistantText(Companies::find($this->company), $this->userId, 'třetí');

    $all = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/conversation/entries?after_seq=0");
    $all->assertOk();
    ApiContract::matches($all, 'GET', '/companies/{company}/conversation/entries');
    expect(array_column($all->json('entries'), 'text'))->toBe(['první', 'druhá', 'třetí'])
        ->and(array_column($all->json('entries'), 'date'))->toBe(['2026-11-09', '2026-11-09', '2026-11-10']);

    $this->withToken($this->token)->getJson("/api/companies/{$this->company}/conversation/entries?after_seq=1&limit=1")
        ->assertOk()->assertJsonCount(1, 'entries')->assertJsonPath('entries.0.text', 'druhá');
    $this->withToken($this->token)->getJson("/api/companies/{$this->company}/conversation/entries?after_seq=3")
        ->assertOk()->assertExactJson(['entries' => []]);
});

it('neplatný vstup je 422, ne chyba serveru', function (string $method, string $path, array $body, string $error) {
    $response = $this->withToken($this->token)->json($method, "/api/companies/{$this->company}/conversation/{$path}", $body);

    $response->assertStatus(422);
    expect($response->json('code') ?? array_key_first($response->json('errors')))->toBe($error);
})->with([
    'prázdný text' => ['PUT', 'messages/019a4f6e-8b7a-7c3d-9e2f-1a2b3c4d5e6f', ['text' => ''], 'text'],
    'text jen z mezer' => ['PUT', 'messages/019a4f6e-8b7a-7c3d-9e2f-1a2b3c4d5e6f', ['text' => '   '], 'text'],
    'text navíc dlouhý' => ['PUT', 'messages/019a4f6e-8b7a-7c3d-9e2f-1a2b3c4d5e6f', ['text' => str_repeat('a', 10001)], 'text'],
    'neplatné datum' => ['GET', 'day?date=2026-02-30', [], 'date'],
    'datum v jiném tvaru' => ['GET', 'day?date=9.11.2026', [], 'date'],
    'datum před spodní mezí' => ['GET', 'day?date=0001-01-01', [], 'date'],
    'bez kurzoru' => ['GET', 'entries', [], 'after_seq'],
    'záporný kurzor' => ['GET', 'entries?after_seq=-1', [], 'after_seq'],
    'limit nad strop' => ['GET', 'entries?after_seq=0&limit=101', [], 'limit'],
]);

it('ID zprávy, které není UUID, je 404', function () {
    conversationMessage($this, 'neni-uuid', 'Ahoj')->assertNotFound();
});
