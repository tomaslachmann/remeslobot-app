<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use Illuminate\Testing\TestResponse;
use Tests\Support\Actions\SetRawTimezone;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Conversations;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Proposals;

/*
 * Šev 1 (#220): po otevření aplikace parťák jednou větou řekne, co se změnilo od Minule, bez
 * Minule co se stalo dnes. Větu skládá kód z čísel (tah `tradesman` přinese #219). Minule je
 * poslední záznam viděný na obrazovce (`PUT …/conversation/seen`); den, kdy ho řemeslník viděl,
 * je den firmy. Na řemeslníka čekají všechny otevřené návrhy firmy, i starší: zakladatel na
 * otázku, které návrhy má vidět v „čeká na tebe“, odpověděl „Všechny návrhy firmy (Doporučeno)“.
 */

beforeEach(function () {
    $this->travelTo('2026-11-09 08:15:00');
    ['token' => $this->token, 'company' => $this->company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->userId = $user->id;
});

function markSeen(mixed $test, mixed $seq): TestResponse
{
    return $test->withToken($test->token)->putJson("/api/companies/{$test->company}/conversation/seen", ['seq' => $seq], IdempotencyKey::header());
}

/** Řemeslník napíše zprávu (`seq` 1, není to věc) a vidí ji: Minule je 1. */
function seenOwnMessage(mixed $test): TestResponse
{
    $test->withToken($test->token)->putJson("/api/companies/{$test->company}/conversation/messages/019a4f6e-8b7a-7c3d-9e2f-1a2b3c4d5e70", ['text' => 'Ahoj.'])->assertOk();

    return markSeen($test, 1);
}

/** @return array<string, mixed>|null */
function changesToday(mixed $test): ?array
{
    $page = $test->withToken($test->token)->getJson("/api/companies/{$test->company}/conversation/day")->assertOk();
    ApiContract::matches($page, 'GET', '/companies/{company}/conversation/day');

    return $page->json('changes');
}

/** Odpověď parťáka, blok a otázka, na kterou řemeslník ještě neodpověděl; vrátí ID otázky. */
function threeThingsOneWaiting(mixed $test): string
{
    $company = Companies::find($test->company);
    $question = Proposals::question($company, Proposals::room($company));
    Conversations::assistantText($company, $test->userId, 'Novák zaplatil.');
    Conversations::append(Actor::assistantFor($company->id, $test->userId), $test->userId, 'block', Conversations::block());
    Conversations::append(Actor::assistantFor($company->id, $test->userId), $test->userId, 'proposal_ref', [], proposalId: $question);

    return $question;
}

it('bez Minule věta shrne dnešek od začátku dne', function () {
    $this->travelTo('2026-11-08 12:00:00');
    Conversations::assistantTexts(Companies::find($this->company), $this->userId, 2);
    $this->travelTo('2026-11-09 08:15:00');
    threeThingsOneWaiting($this);
    $this->withToken($this->token)->putJson("/api/companies/{$this->company}/conversation/messages/019a4f6e-8b7a-7c3d-9e2f-1a2b3c4d5e6f", ['text' => 'Co dál?'])->assertOk();

    expect(changesToday($this))->toBe(['seen_seq' => null, 'seen_on' => null, 'things' => 3, 'waiting' => 1, 'sentence' => 'Dnes se staly 3 věci, 1 čeká na tebe.']);
});

it('bez Minule a bez dnešních věcí řekne, že dnes nic nového není', function () {
    $this->travelTo('2026-11-08 12:00:00');
    Conversations::assistantText(Companies::find($this->company), $this->userId);
    $this->travelTo('2026-11-09 08:15:00');

    expect(changesToday($this)['sentence'] ?? null)->toBe('Dnes nic nového.');
});

it('při úplném startu, kdy v rozhovoru nic není, se parťák zeptá, jestli má něco udělat', function () {
    $this->withToken($this->token)->putJson("/api/companies/{$this->company}/conversation/messages/019a4f6e-8b7a-7c3d-9e2f-1a2b3c4d5e6f", ['text' => 'Ahoj.'])->assertOk();

    expect(changesToday($this))->toBe(['seen_seq' => null, 'seen_on' => null, 'things' => 0, 'waiting' => 0, 'sentence' => 'Mám něco udělat?']);
});

it('nový člen s prázdným rozhovorem, kterému ve firmě čeká návrh, nemá úplný start', function () {
    $company = Companies::find($this->company);
    Proposals::question($company, Proposals::room($company));

    expect(changesToday($this))->toBe(['seen_seq' => null, 'seen_on' => null, 'things' => 0, 'waiting' => 1, 'sentence' => 'Dnes nic nového, 1 čeká na tebe.']);
});

it('na řemeslníka čekají všechny otevřené návrhy, i ty starší než Minule', function () {
    threeThingsOneWaiting($this);
    markSeen($this, 3)->assertOk();

    expect(changesToday($this))->toMatchArray(['things' => 0, 'waiting' => 1, 'sentence' => 'Od minula nic nového, 1 čeká na tebe.']);
});

it('na řemeslníka čekají všechny otevřené návrhy firmy, i ty, na které jeho rozhovor neodkazuje', function () {
    $company = Companies::find($this->company);
    $question = Proposals::question($company, Proposals::room($company));
    Proposals::question($company, Proposals::room($company, '+420777123457'));
    seenOwnMessage($this)->assertOk();

    expect(changesToday($this))->toMatchArray(['things' => 0, 'waiting' => 2, 'sentence' => 'Od minula nic nového, 2 čekají na tebe.'])
        ->and(Proposals::answer($company, $this->userId, $question, ['option' => 'zítra'])->ok())->toBeTrue()
        ->and(changesToday($this))->toMatchArray(['waiting' => 1]);
});

it('návrhy jiné firmy na řemeslníka nečekají', function () {
    ['company' => $foreign] = CompanyDetailsApi::owner($this);
    $other = Companies::find($foreign);
    Proposals::question($other, Proposals::room($other));
    seenOwnMessage($this)->assertOk();

    expect(changesToday($this))->toMatchArray(['waiting' => 0, 'sentence' => 'Od minula nic nového.']);
});

it('věta říká, kolik věcí přibylo od Minule a kolik z nich čeká na řemeslníka', function () {
    Conversations::assistantText(Companies::find($this->company), $this->userId);
    $seen = markSeen($this, 1);
    $seen->assertOk()->assertExactJson(['seen_seq' => 1]);
    ApiContract::matches($seen, 'PUT', '/companies/{company}/conversation/seen');
    expect(changesToday($this))->toBe(['seen_seq' => 1, 'seen_on' => '2026-11-09', 'things' => 0, 'waiting' => 0, 'sentence' => 'Od minula nic nového.']);

    $this->withToken($this->token)->putJson("/api/companies/{$this->company}/conversation/messages/019a4f6e-8b7a-7c3d-9e2f-1a2b3c4d5e6f", ['text' => 'Ještě něco?'])->assertOk();
    threeThingsOneWaiting($this);

    expect(changesToday($this))->toBe(['seen_seq' => 1, 'seen_on' => '2026-11-09', 'things' => 3, 'waiting' => 1, 'sentence' => 'Od minula se staly 3 věci, 1 čeká na tebe.']);
});

it('odkdy se počítá, říká den firmy, kdy řemeslník rozhovor viděl', function () {
    seenOwnMessage($this)->assertOk()->assertExactJson(['seen_seq' => 1]);
    threeThingsOneWaiting($this);

    $this->travelTo('2026-11-10 07:00:00');
    expect(changesToday($this)['sentence'] ?? null)->toBe('Od včera se staly 3 věci, 1 čeká na tebe.');
    $this->travelTo('2026-11-12 07:00:00');
    expect(changesToday($this))->toMatchArray(['seen_on' => '2026-11-09', 'sentence' => 'Od 9. 11. se staly 3 věci, 1 čeká na tebe.']);

    markSeen($this, 4)->assertOk()->assertExactJson(['seen_seq' => 4]);
    expect(changesToday($this))->toBe(['seen_seq' => 4, 'seen_on' => '2026-11-12', 'things' => 0, 'waiting' => 1, 'sentence' => 'Od minula nic nového, 1 čeká na tebe.']);
});

it('návrh, na který řemeslník už odpověděl, na něj nečeká', function () {
    seenOwnMessage($this)->assertOk();
    $question = threeThingsOneWaiting($this);

    expect(Proposals::answer(Companies::find($this->company), $this->userId, $question, ['option' => 'zítra'])->ok())->toBeTrue()
        ->and(changesToday($this)['sentence'] ?? null)->toBe('Od minula se staly 3 věci.');
});

it('den, kdy řemeslník rozhovor viděl, je den firmy: po půlnoci v Praze je to už dnešek', function () {
    $this->travelTo('2026-11-09 23:30:00');
    seenOwnMessage($this)->assertOk();
    $this->travelTo('2026-11-10 10:00:00');

    expect(changesToday($this))->toMatchArray(['seen_on' => '2026-11-10', 'sentence' => 'Od minula nic nového.']);
});

it('dnešek, ke kterému věta patří, je den firmy: po půlnoci v Praze mluví o včerejšku', function () {
    seenOwnMessage($this)->assertOk();
    threeThingsOneWaiting($this);
    $this->travelTo('2026-11-09 23:30:00');

    $page = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/conversation/day")->assertOk();

    expect($page->json('date'))->toBe('2026-11-10')
        ->and($page->json('changes.sentence'))->toBe('Od včera se staly 3 věci, 1 čeká na tebe.');
});

it('den, kdy řemeslník rozhovor viděl, je den firmy i mimo Evropu: večer v New Yorku je pořád týž den', function () {
    app(Actions::class)->run(Actor::system($this->company), new SetRawTimezone('America/New_York'));
    // 9. 11. ve 22:00 v New Yorku, v Praze už 10. 11.
    $this->travelTo('2026-11-10 03:00:00');
    seenOwnMessage($this)->assertOk();
    $this->travelTo('2026-11-10 15:00:00');

    expect(changesToday($this))->toMatchArray(['seen_on' => '2026-11-09', 'sentence' => 'Od včera nic nového.']);
});

it('věta má správný tvar po číslovce', function (int $things, int $waiting, string $sentence) {
    seenOwnMessage($this)->assertOk();
    $company = Companies::find($this->company);
    for ($i = 0; $i < $things; $i++) {
        $refs = $i < $waiting ? ['proposalId' => Proposals::question($company, Proposals::room($company, '+42077712345'.$i))] : [];
        Conversations::append(Actor::assistantFor($company->id, $this->userId), $this->userId, $refs === [] ? 'text_assistant' : 'proposal_ref', $refs === [] ? ['text' => 'x'] : [], ...$refs);
    }

    expect(changesToday($this)['sentence'] ?? null)->toBe($sentence);
})->with([
    'jedna, nic nečeká' => [1, 0, 'Od minula se stala 1 věc.'],
    'dvě, dvě čekají' => [2, 2, 'Od minula se staly 2 věci, 2 čekají na tebe.'],
    'pět, pět čeká' => [5, 5, 'Od minula se stalo 5 věcí, 5 čeká na tebe.'],
]);

it('věta o změnách patří jen k dnešku', function () {
    seenOwnMessage($this)->assertOk();
    $this->travelTo('2026-11-10 07:00:00');

    expect($this->withToken($this->token)->getJson("/api/companies/{$this->company}/conversation/day?date=2026-11-09")->assertOk()->json('changes'))->toBeNull()
        ->and(changesToday($this))->not->toBeNull();
});

it('Minule se posouvá jen dopředu; starší seq vrátí to platné', function () {
    Conversations::assistantTexts(Companies::find($this->company), $this->userId, 3);
    markSeen($this, 3)->assertOk();

    markSeen($this, 1)->assertOk()->assertExactJson(['seen_seq' => 3]);
    expect(changesToday($this)['seen_seq'] ?? null)->toBe(3);
});

it('seq, který v rozhovoru není, je odmítnutí; neplatný vstup 422', function () {
    Conversations::assistantTexts(Companies::find($this->company), $this->userId, 2);

    $unknown = markSeen($this, 3);

    $unknown->assertStatus(422)->assertExactJson(['code' => 'unknown_seq', 'message' => 'Takový záznam v rozhovoru není.']);
    ApiContract::matches($unknown, 'PUT', '/companies/{company}/conversation/seen');
    expect(changesToday($this))->toMatchArray(['seen_seq' => null, 'seen_on' => null]);
    foreach ([0, -1, 'x', null, 1.5] as $invalid) {
        expect(markSeen($this, $invalid)->assertStatus(422)->json('errors'))->toHaveKey('seq');
    }
});

it('v prázdném rozhovoru seq 0 Minule nevytvoří: parťák se pořád ptá, jestli má něco udělat', function () {
    expect(markSeen($this, 0)->assertStatus(422)->json('errors'))->toHaveKey('seq')
        ->and(changesToday($this))->toBe(['seen_seq' => null, 'seen_on' => null, 'things' => 0, 'waiting' => 0, 'sentence' => 'Mám něco udělat?']);
});
