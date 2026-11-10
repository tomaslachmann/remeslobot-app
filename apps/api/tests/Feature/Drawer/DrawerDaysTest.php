<?php

use App\Domain\Actions\Actor;
use App\Domain\Calendar\Actions\SetCalendarSettings;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\StepKind;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\Appointments;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Šev 1 (#290): přihrádka Dny. Den je den rozhovoru řemeslníka s věcmi (co udělal parťák), v detailu
 * jsou zastávky (proběhlé návštěvy) a kroky parťáka z deníku, jen ke čtení. Den určuje pásmo firmy.
 */

beforeEach(function () {
    $this->travelTo('2026-11-02 09:00:00');
    ['token' => $this->token, 'company' => $this->company, 'user' => $this->user] = CompanyDetailsApi::owner($this);
    $this->firm = Companies::find($this->company);
});

/** Výpis dnů přihlášeného řemeslníka. */
function drawerDays(mixed $test, array $query = [], ?string $token = null, ?string $company = null): TestResponse
{
    return $test->withToken($token ?? $test->token)->getJson('/api/companies/'.($company ?? $test->company).'/drawer/days?'.http_build_query($query));
}

/** Detail dne přihlášeného řemeslníka. */
function drawerDay(mixed $test, string $date, ?string $token = null, ?string $company = null): TestResponse
{
    return $test->withToken($token ?? $test->token)->getJson('/api/companies/'.($company ?? $test->company)."/drawer/days/{$date}");
}

/** Dny od 2. do 6. 11. s věcmi 4, 2, 0 (jen zpráva řemeslníka, ta se nepočítá), 5 a 1; na konci je večer 6. 11. */
function drawerDaysFilled(mixed $test): void
{
    foreach ([[2, 4], [3, 2], [5, 5], [6, 1]] as [$day, $things]) {
        $test->travelTo(sprintf('2026-11-%02d 09:00:00', $day));
        Conversations::assistantTexts($test->firm, $test->user->id, $things);
    }
    $test->travelTo('2026-11-04 09:00:00');
    $test->withToken($test->token)->putJson("/api/companies/{$test->company}/conversation/messages/".Str::uuid7(), ['text' => 'Jen já.'])->assertOk();
    $test->travelTo('2026-11-06 20:00:00');
}

it('vypíše dny s věcmi od nejnovějšího, den bez věcí přeskočí a dnešek se jmenuje Dnes', function () {
    drawerDaysFilled($this);

    $days = drawerDays($this)->assertOk();

    expect($days->json('items'))->toBe([
        ['date' => '2026-11-06', 'things' => 1, 'line' => 'Dnes · 1 věc'],
        ['date' => '2026-11-05', 'things' => 5, 'line' => 'čtvrtek · 5 věcí'],
        ['date' => '2026-11-03', 'things' => 2, 'line' => 'úterý · 2 věci'],
        ['date' => '2026-11-02', 'things' => 4, 'line' => 'pondělí · 4 věci'],
    ])->and($days->json('count'))->toBe(4)->and($days->json('next_cursor'))->toBeNull();
    ApiContract::matches($days, 'GET', '/companies/{company}/drawer/days');
});

it('výpis stránkuje kurzorem a stránky na sebe navazují', function () {
    drawerDaysFilled($this);

    $first = drawerDays($this, ['limit' => 3])->assertOk();
    $second = drawerDays($this, ['limit' => 3, 'cursor' => $first->json('next_cursor')])->assertOk();

    expect($first->json('items.*.date'))->toBe(['2026-11-06', '2026-11-05', '2026-11-03'])
        ->and($first->json('next_cursor'))->toBe('2026-11-03')
        ->and($second->json('items.*.date'))->toBe(['2026-11-02'])
        ->and($second->json('count'))->toBe(4)
        ->and($second->json('next_cursor'))->toBeNull();
});

it('špatný kurzor a počet mimo meze jsou chyba požadavku', function (array $query) {
    drawerDays($this, $query)->assertUnprocessable();
})->with([
    'kurzor, který není den' => [['cursor' => 'včera']],
    'nula dnů' => [['limit' => 0]],
    'moc dnů' => [['limit' => 51]],
]);

it('dlaždice Dny nese počet dnů s věcmi', function () {
    $entry = fn (): array => collect($this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer")->assertOk()->json('sections'))->firstWhere('name', 'days');

    $empty = $entry();
    drawerDaysFilled($this);

    expect($empty['count'])->toBe(0)->and($entry()['count'])->toBe(4);
});

/** Krok parťáka zapsaný do deníku a jeho místo v rozhovoru uživatele `$userId` (záznam `step_ref`). */
function drawerDaysStep(mixed $test, StepKind $kind, ?string $userId = null): string
{
    $step = (string) CompanyActions::run($test->firm, new RecordStep($kind))->data['step_id'];
    Conversations::append(Actor::system($test->firm->id), $userId ?? $test->user->id, 'step_ref', [], stepId: $step);

    return $step;
}

it('detail dne nese řádek dne, zastávky a kroky z mého rozhovoru od nejstaršího', function () {
    $customer = People::create($this->firm, 'Jana Horáková', '+420777000111');
    $job = Jobs::create($this->firm, $customer, 'Podlaha 2026', 'Na Ořechovce 14, Praha');
    CompanyActions::run($this->firm, new SetCalendarSettings(array_fill(1, 5, [['08:00', '16:00']]), Appointments::SURVEY_MINUTES, null));
    $visit = (new Appointments($this->firm, $this->user->id, $customer, $job))->agreed(Appointments::slot('2026-11-04 08:00'));
    $this->travelTo(Appointments::at('2026-11-04 10:00'));
    Conversations::assistantTexts($this->firm, $this->user->id, 2);
    $did = drawerDaysStep($this, StepKind::Did);
    $this->travel(5)->minutes();
    $proposed = drawerDaysStep($this, StepKind::Proposed);
    $this->travelTo(Appointments::at('2026-11-05 10:00'));
    drawerDaysStep($this, StepKind::Discarded);

    $day = drawerDay($this, '2026-11-04')->assertOk();

    expect($day->json('day'))->toBe(['date' => '2026-11-04', 'things' => 4, 'line' => 'středa · 4 věci'])
        ->and($day->json('stops'))->toHaveCount(1)
        ->and($day->json('stops.0'))->toMatchArray(['address' => "visits/{$visit}", 'kind' => 'visits', 'title' => 'Podlaha 2026', 'date' => '2026-11-04T08:00:00+01:00'])
        ->and($day->json('steps.*.id'))->toBe([$did, $proposed])
        ->and($day->json('steps.*.kind'))->toBe(['did', 'proposed'])
        ->and($day->json('steps.0.at'))->toBe('2026-11-04T10:00:00+01:00');
    ApiContract::matches($day, 'GET', '/companies/{company}/drawer/days/{date}');
});

it('kroky v detailu dne jsou jen z rozhovoru toho, kdo čte: kolega ve firmě cizí kroky nevidí', function () {
    ['token' => $colleagueToken, 'user' => $colleague] = CompanyDetailsApi::owner($this);
    Companies::addMember($this->firm, $colleague, 'member');
    $mine = drawerDaysStep($this, StepKind::Did);
    $theirs = drawerDaysStep($this, StepKind::Discarded, $colleague->id);
    $orphan = (string) CompanyActions::run($this->firm, new RecordStep(StepKind::Proposed))->data['step_id'];

    expect(drawerDay($this, '2026-11-02')->json('steps.*.id'))->toBe([$mine])
        ->and(drawerDay($this, '2026-11-02', $colleagueToken)->json('steps.*.id'))->toBe([$theirs])
        ->and(drawerDay($this, '2026-11-02')->json('steps.*.id'))->not->toContain($orphan);
});

it('věc a krok po půlnoci místního času patří do místního dne, ne do dne v UTC', function () {
    // 00:30 v Praze 5. 11. je 23:30 UTC 4. 11.
    $this->travelTo(Appointments::at('2026-11-05 00:30'));
    Conversations::assistantText($this->firm, $this->user->id);
    $step = drawerDaysStep($this, StepKind::Did);

    $local = drawerDay($this, '2026-11-05')->assertOk();

    expect($local->json('day.things'))->toBe(2)
        ->and($local->json('steps.*.id'))->toBe([$step])
        ->and($local->json('steps.0.at'))->toBe('2026-11-05T00:30:00+01:00')
        ->and(drawerDay($this, '2026-11-04')->json('day.things'))->toBe(0)
        ->and(drawerDay($this, '2026-11-04')->json('steps'))->toBe([])
        ->and(drawerDays($this)->json('items.0.date'))->toBe('2026-11-05');
});

it('vícedenní návštěva je zastávkou v každém dni, který zasáhla', function () {
    $customer = People::create($this->firm, 'Jana Horáková', '+420777000111');
    $job = Jobs::create($this->firm, $customer, 'Podlaha 2026', 'Na Ořechovce 14, Praha');
    CompanyActions::run($this->firm, new SetCalendarSettings(array_fill(1, 5, [['08:00', '16:00']]), Appointments::SURVEY_MINUTES, null));
    $scene = new Appointments($this->firm, $this->user->id, $customer, $job);
    $work = Appointments::id($scene->hold($scene->tradesman(), [Appointments::slot('2026-11-03 09:00', 120), Appointments::slot('2026-11-04 09:00', 120)], AppointmentKind::Work));
    Appointments::ok($scene->confirm($scene->customer(), $work));
    $this->travelTo(Appointments::at('2026-11-06 10:00'));

    expect(drawerDay($this, '2026-11-03')->json('stops.*.address'))->toBe(["visits/{$work}"])
        ->and(drawerDay($this, '2026-11-04')->json('stops.*.address'))->toBe(["visits/{$work}"])
        ->and(drawerDay($this, '2026-11-04')->json('stops.0.date'))->toBe('2026-11-03T09:00:00+01:00')
        ->and(drawerDay($this, '2026-11-05')->json('stops'))->toBe([]);
});

it('den, kdy nic nebylo, je prázdný detail; datum mimo kalendář je 404', function () {
    $empty = drawerDay($this, '2026-11-01')->assertOk();

    expect($empty->json())->toBe(['day' => ['date' => '2026-11-01', 'things' => 0, 'line' => 'neděle · 0 věcí'], 'stops' => [], 'steps' => []]);
    drawerDay($this, '2026-13-45')->assertNotFound();
});

it('firma A nedostane nic z firmy B ani přes ID firmy B', function () {
    Conversations::assistantTexts($this->firm, $this->user->id, 3);
    ['token' => $foreignToken, 'company' => $foreign] = CompanyDetailsApi::owner($this);

    expect(drawerDays($this, token: $foreignToken, company: $foreign)->assertOk()->json('items'))->toBe([])
        ->and(drawerDay($this, '2026-11-02', $foreignToken, $foreign)->assertOk()->json('day.things'))->toBe(0);
    drawerDays($this, company: $foreign)->assertNotFound();
    drawerDay($this, '2026-11-02', company: $foreign)->assertNotFound();
});

it('kolega ve stejné firmě moje dny nevidí', function () {
    ['token' => $colleagueToken, 'user' => $colleague] = CompanyDetailsApi::owner($this);
    Companies::addMember($this->firm, $colleague, 'member');
    Conversations::assistantTexts($this->firm, $this->user->id, 3);

    expect(drawerDays($this)->json('items.0.things'))->toBe(3)
        ->and(drawerDays($this, token: $colleagueToken)->assertOk()->json('items'))->toBe([])
        ->and(drawerDay($this, '2026-11-02', $colleagueToken)->assertOk()->json('day.things'))->toBe(0);
});
