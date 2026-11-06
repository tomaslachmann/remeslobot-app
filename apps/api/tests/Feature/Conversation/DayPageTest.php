<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Actions\SetRawTimezone;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Conversations;

/*
 * Šev 1 (#220): den rozhovoru je stránka a poslední dřívější den s věcmi se nad ní složí do
 * jednoho řádku („středa · 9 věcí“). Věc je záznam, který nenapsal řemeslník sám. Den určuje
 * pásmo firmy (zakladatel 4. 11. 2026).
 */

beforeEach(function () {
    ['token' => $this->token, 'company' => $this->company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->userId = $user->id;
});

/** Den rozhovoru přihlášeného řemeslníka; bez `$date` dnešek firmy. */
function dayPage(mixed $test, ?string $date = null): TestResponse
{
    $query = $date === null ? '' : "?date={$date}";

    return $test->withToken($test->token)->getJson("/api/companies/{$test->company}/conversation/day{$query}")->assertOk();
}

it('nad dneškem je včerejšek složený do jednoho řádku; zprávy řemeslníka se do věcí nepočítají', function () {
    $this->travelTo('2026-11-03 09:00:00');
    Conversations::assistantTexts(Companies::find($this->company), $this->userId, 2);
    $this->travelTo('2026-11-04 09:00:00');
    $this->withToken($this->token)->putJson("/api/companies/{$this->company}/conversation/messages/".Str::uuid7(), ['text' => 'Co mám zítra?'])->assertOk();
    Conversations::assistantTexts(Companies::find($this->company), $this->userId, 2);
    Conversations::append(Actor::assistantFor($this->company, $this->userId), $this->userId, 'block', Conversations::block());
    $this->travelTo('2026-11-05 09:00:00');

    $today = dayPage($this);

    expect($today->json('date'))->toBe('2026-11-05')
        ->and($today->json('previous_day'))->toBe(['date' => '2026-11-04', 'things' => 3, 'line' => 'středa · 3 věci']);
    ApiContract::matches($today, 'GET', '/companies/{company}/conversation/day');
    expect(dayPage($this, '2026-11-04')->json('previous_day'))->toBe(['date' => '2026-11-03', 'things' => 2, 'line' => 'úterý · 2 věci']);
});

it('prázdný včerejšek nahradí poslední den, kdy něco bylo; den jen se zprávami řemeslníka se nepočítá', function () {
    $this->travelTo('2026-11-04 09:00:00');
    Conversations::assistantTexts(Companies::find($this->company), $this->userId, 4);
    $this->travelTo('2026-11-05 09:00:00');
    $this->withToken($this->token)->putJson("/api/companies/{$this->company}/conversation/messages/".Str::uuid7(), ['text' => 'Jen já.'])->assertOk();
    $this->travelTo('2026-11-07 09:00:00');

    expect(dayPage($this)->json('previous_day'))->toBe(['date' => '2026-11-04', 'things' => 4, 'line' => 'středa · 4 věci'])
        ->and(dayPage($this, '2026-11-04')->json('previous_day'))->toBeNull();
});

it('řádek má správný tvar po číslovce', function (int $things, string $line) {
    $this->travelTo('2026-11-08 12:00:00');
    Conversations::assistantTexts(Companies::find($this->company), $this->userId, $things);
    $this->travelTo('2026-11-09 12:00:00');

    expect(dayPage($this)->json('previous_day.line'))->toBe($line);
})->with([
    'jedna' => [1, 'neděle · 1 věc'],
    'dvě' => [2, 'neděle · 2 věci'],
    'pět' => [5, 'neděle · 5 věcí'],
]);

it('včerejšek je den firmy: po půlnoci v Praze patří večerní věci ke včerejšku, i když v UTC je pořád týž den', function () {
    $this->travelTo('2026-11-04 22:30:00');
    Conversations::assistantTexts(Companies::find($this->company), $this->userId, 1);
    $this->travelTo('2026-11-04 23:30:00');

    $page = dayPage($this);

    expect($page->json('date'))->toBe('2026-11-05')->and($page->json('entries'))->toBe([])
        ->and($page->json('previous_day'))->toBe(['date' => '2026-11-04', 'things' => 1, 'line' => 'středa · 1 věc']);
});

it('den i včerejšek se řídí pásmem firmy, ne Prahou ani UTC', function () {
    app(Actions::class)->run(Actor::system($this->company), new SetRawTimezone('America/New_York'));
    $this->travelTo('2026-11-04 02:00:00');
    Conversations::assistantTexts(Companies::find($this->company), $this->userId, 1);
    $this->travelTo('2026-11-05 03:00:00');
    Conversations::assistantTexts(Companies::find($this->company), $this->userId, 2);

    $page = dayPage($this);

    expect($page->json('date'))->toBe('2026-11-04')->and($page->json('entries'))->toHaveCount(2)
        ->and($page->json('previous_day'))->toBe(['date' => '2026-11-03', 'things' => 1, 'line' => 'úterý · 1 věc']);
});
