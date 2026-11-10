<?php

use App\Domain\Actions\Actor;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\InitiatedBy;
use Illuminate\Testing\TestResponse;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Conversations;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Proposals\FixedTurnOrigins;

/*
 * Šev 1 (#291): vrácení kroku z deníku nad skutečným exekutorem návrhů a deníkem zpráv. Řemeslník
 * schválí odpověď zákazníkovi, exekutor ji zařadí a zapíše krok; deník u kroku ukáže, do kdy jde
 * zprávu vrátit, a vrací se stejným příkazem jako v místnosti (#464). Co k zákazníkovi odešlo, vrátit
 * nejde. Konzumenti vidí jen commitnuté události, proto čistá databáze.
 */
uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    Outbound::at('2026-11-03 10:00');
    ['token' => $this->token, 'company' => $this->company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->firm = Companies::find($this->company);
    $this->customer = Outbound::customer($this->firm, 'sms');
    FixedTurnOrigins::allow(InitiatedBy::Reply);
    $approval = Proposals::approval($this->firm, $this->customer['room'], ['type' => 'customer_reply', 'input' => [
        'initiated_by' => 'reply', 'reply' => ['text' => 'Ozvu se zítra.'], 'reply_to_input_id' => $this->customer['input'],
    ]]);
    // Návrh v testu nemá skutečný tah, záznam karty v rozhovoru řemeslníka proto zapíše test (deník
    // ukazuje jen kroky z rozhovoru čtenáře).
    Conversations::append(Actor::system($this->firm->id), $user->id, 'proposal_ref', [], proposalId: $approval);
    Proposals::answer($this->firm, $user->id, $approval, ['decision' => 'approve']);
    stepLogSettle();
});

afterEach(fn () => Outbound::resetClock());

function stepLogSettle(): void
{
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);
}

/** @return list<array<string, mixed>> */
function stepLogRows(mixed $test): array
{
    return $test->withToken($test->token)->getJson("/api/companies/{$test->company}/drawer/steps")->assertOk()->json('items');
}

/** @param  array<string, mixed>  $row */
function stepLogUndo(mixed $test, array $row): TestResponse
{
    return $test->withToken($test->token)
        ->postJson("/api/companies/{$test->company}/rooms/{$row['message']['room_id']}/messages/{$row['message']['id']}/undo", [], IdempotencyKey::header());
}

/** SMS, které zákazníkovi odešly (bez kódu pro přihlášení řemeslníka). */
function stepLogSms(): array
{
    return array_values(array_map(fn (array $sms) => $sms['text'], array_filter(Outbound::sms(), fn (array $sms) => $sms['phone'] === '+420731000111')));
}

it('schválená odpověď je v deníku krokem, který jde vrátit, dokud čeká; po vrácení neodejde', function () {
    $rows = stepLogRows($this);

    stepLogUndo($this, $rows[0])->assertOk();
    stepLogSettle();
    Outbound::dispatch('2026-11-03 10:02');
    stepLogSettle();

    expect(array_column($rows, 'kind'))->toBe(['did', 'proposed'])
        ->and($rows[0])->toMatchArray(['command' => 'customer_reply', 'command_outcome' => 'ok', 'room_id' => $this->customer['room']])
        ->and($rows[0]['proposal']['outcome'])->toBe('approved')
        ->and($rows[0]['message'])->toMatchArray(['status' => 'queued', 'undo_until' => '2026-11-03T09:01:00.000000Z'])
        ->and(stepLogRows($this)[0]['message'])->toMatchArray(['status' => 'undone', 'undo_until' => null])
        ->and(stepLogSms())->toBe([]);
});

it('odpověď, která k zákazníkovi odešla, z deníku vrátit nejde', function () {
    Outbound::dispatch('2026-11-03 10:02');
    stepLogSettle();
    $row = stepLogRows($this)[0];

    expect($row['message'])->toMatchArray(['status' => 'sent', 'undo_until' => null])
        ->and(stepLogUndo($this, $row)->assertUnprocessable()->json('code'))->toBe('already_dispatched')
        ->and(stepLogSms())->toHaveCount(1);
});
