<?php

use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\InitiatedBy;
use Illuminate\Testing\TestResponse;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;

/*
 * Šev 1 (#291): zpráva, kterou Bára pošle zákazníkovi sama bez návrhu (připomínka), má záznam v rozhovoru
 * řemeslníka, za kterého jedná (zakladatel 10. 11. 2026: „Zapsat do rozhovoru“): uvidí ji v Dnech i v deníku
 * a vrátí ji, dokud neodešla. Bez tahu člena jedná za vlastníka firmy; kolega ani jiná firma ji nevidí.
 * Krok zapisuje skutečný konzument deníku zpráv, proto čistá databáze.
 */
uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    Outbound::at('2026-11-03 10:00');
    ['token' => $this->token, 'company' => $this->company] = CompanyDetailsApi::owner($this);
    $this->firm = Companies::find($this->company);
    ['token' => $this->colleagueToken, 'user' => $colleague] = CompanyDetailsApi::owner($this);
    Companies::addMember($this->firm, $colleague, 'member');
    $this->customer = Outbound::customer($this->firm, 'sms');
    $this->reminder = Outbound::queued($this->firm, Outbound::send($this->firm, $this->customer['room'], new ReminderTemplate, InitiatedBy::Assistant))->id;
    messageStepSettle();
});

afterEach(fn () => Outbound::resetClock());

function messageStepSettle(): void
{
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);
}

/** @return list<array<string, mixed>> */
function messageStepRows(mixed $test, ?string $token = null, ?string $company = null): array
{
    return $test->withToken($token ?? $test->token)->getJson('/api/companies/'.($company ?? $test->company).'/drawer/steps')->assertOk()->json('items');
}

/** @return list<string> ID kroků v detailu dne 3. 11. 2026, jak ho vidí řemeslník s tokenem `$token`. */
function messageStepDay(mixed $test, ?string $token = null): array
{
    return $test->withToken($token ?? $test->token)->getJson("/api/companies/{$test->company}/drawer/days/2026-11-03")->assertOk()->json('steps.*.id');
}

/** @param  array<string, mixed>  $row */
function messageStepUndo(mixed $test, array $row): TestResponse
{
    return $test->withToken($test->token)
        ->postJson("/api/companies/{$test->company}/rooms/{$row['message']['room_id']}/messages/{$row['message']['id']}/undo", [], IdempotencyKey::header());
}

/** SMS, které zákazníkovi odešly (bez kódu pro přihlášení řemeslníka). */
function messageStepSms(): array
{
    return array_values(array_filter(Outbound::sms(), fn (array $sms) => $sms['phone'] === '+420731000111'));
}

it('připomínku, kterou Bára poslala sama, vidí v deníku i v Dnech vlastník, za kterého jedná; kolega ne', function () {
    $rows = messageStepRows($this);

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['kind' => 'did', 'command' => null, 'command_outcome' => null, 'proposal' => null, 'room_id' => $this->customer['room']])
        ->and($rows[0]['message'])->toMatchArray(['id' => $this->reminder, 'template' => 'test_reminder', 'status' => 'queued', 'undo_until' => '2026-11-03T09:01:00.000000Z'])
        ->and(messageStepDay($this))->toBe([$rows[0]['id']])
        ->and(messageStepRows($this, $this->colleagueToken))->toBe([])
        ->and(messageStepDay($this, $this->colleagueToken))->toBe([]);
});

it('do konce okna jde z deníku vrátit a neodejde; druhé ťuknutí nic nezmění', function () {
    $row = messageStepRows($this)[0];

    messageStepUndo($this, $row)->assertOk();
    messageStepUndo($this, $row)->assertOk();
    Outbound::dispatch('2026-11-03 10:02');
    messageStepSettle();
    $after = messageStepRows($this);

    expect($after)->toHaveCount(1)
        ->and($after[0]['message'])->toMatchArray(['status' => 'undone', 'undo_until' => null])
        ->and(messageStepSms())->toBe([]);
});

it('zprávu, která k zákazníkovi odešla, vrátit nejde: týž krok má stav odesláno', function () {
    Outbound::dispatch('2026-11-03 10:02');
    messageStepSettle();
    $rows = messageStepRows($this);

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['message'])->toMatchArray(['status' => 'sent', 'undo_until' => null])
        ->and(messageStepUndo($this, $rows[0])->assertUnprocessable()->json('code'))->toBe('already_dispatched')
        ->and(messageStepSms())->toHaveCount(1);
});

it('jiná firma krok nevidí ani ve svém deníku, ani v deníku cizí firmy', function () {
    ['token' => $otherToken, 'company' => $other] = CompanyDetailsApi::owner($this);

    $this->withToken($otherToken)->getJson("/api/companies/{$this->company}/drawer/steps")->assertNotFound();

    expect(messageStepRows($this, $otherToken, $other))->toBe([]);
});
