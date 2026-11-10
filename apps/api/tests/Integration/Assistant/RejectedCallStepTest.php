<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Assistant\TradesmanTestMode;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteNote;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Rooms;

/*
 * Šev 1 (#291): příkaz, který Bára v tahu poslala a `Actions::run` ho odmítl, je v deníku krok „zahodila“
 * (zakladatel 10. 11. 2026: „Krok při odmítnutí“). Krok má místo v rozhovoru toho, za koho Bára v tahu
 * jednala, takže ho vidí jen on; bez člena (rozhovor se zákazníkem) jedná za vlastníka firmy. Tah s fake
 * modelem jde skutečným jádrem, kroky tahu se zapisují mimo transakci testu, proto čistá databáze.
 */
uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    ['token' => $this->token, 'company' => $this->company] = CompanyDetailsApi::owner($this);
    $this->firm = Companies::find($this->company);
    ['token' => $this->colleagueToken, 'user' => $this->colleague] = CompanyDetailsApi::owner($this);
    Companies::addMember($this->firm, $this->colleague, 'member');
    // Testovací režim řemeslníka bere vstupy z kanálu `phone` (vzkaz z hovoru), zákazník je tam taky.
    $this->room = (string) Rooms::hiddenCall($this->firm, 'call-1', 'Vzkaz: kape mi baterie.')->roomId;
});

/** @return list<array<string, mixed>> */
function rejectedCallRows(mixed $test, ?string $token = null, ?string $company = null): array
{
    return $test->withToken($token ?? $test->token)->getJson('/api/companies/'.($company ?? $test->company).'/drawer/steps')->assertOk()->json('items');
}

/** Tah, ve kterém Bára zavolá zápis poznámky s textem `$note`. */
function rejectedCallTurn(mixed $test, string $note, AssistantMode $mode): void
{
    FakeModel::swap([Reply::withToolCall('write_note', ['text' => $note], id: 'call_note'), Reply::withText('Dám vědět.')]);
    Turns::run($test->firm, $test->room, $mode);
}

it('odmítnutý příkaz z tahu kolegy je „zahodila“ s výsledkem příkazu jen v jeho deníku', function () {
    TradesmanTestMode::$actsFor = $this->colleague->id;

    rejectedCallTurn($this, WriteNote::REJECTED, AssistantMode::Tradesman);
    $rows = rejectedCallRows($this, $this->colleagueToken);
    $step = CompanyContext::run($this->firm->id, fn () => AssistantStep::query()->sole());

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['kind' => 'discarded', 'command' => null, 'command_outcome' => 'rejected', 'proposal' => null, 'message' => null])
        ->and($step->result)->toEqual(['outcome' => 'rejected', 'reason' => 'Poznámku teď nejde zapsat.', 'tool' => 'write_note'])
        ->and($step->turn_id)->toBe(Turns::all($this->firm)[0]->id)
        ->and(rejectedCallRows($this))->toBe([]);
});

it('odmítnutý příkaz z rozhovoru se zákazníkem vidí vlastník, za kterého Bára jedná; kolega ani jiná firma ne', function () {
    ['token' => $otherToken, 'company' => $other] = CompanyDetailsApi::owner($this);

    $this->room = (string) Rooms::sms($this->firm, '+420777123456', 'Kape mi baterie.')->roomId;

    rejectedCallTurn($this, WriteNote::REJECTED, AssistantMode::Customer);

    expect(array_column(rejectedCallRows($this), 'command_outcome'))->toBe(['rejected'])
        ->and(rejectedCallRows($this, $this->colleagueToken))->toBe([])
        ->and(rejectedCallRows($this, $otherToken, $other))->toBe([]);
});

it('provedený příkaz krok „zahodila“ nemá', function () {
    TradesmanTestMode::$actsFor = $this->colleague->id;

    rejectedCallTurn($this, 'Zavolat kvůli kotli', AssistantMode::Tradesman);

    expect(WriteNote::$executed)->toBe(['Zavolat kvůli kotli'])
        ->and(rejectedCallRows($this, $this->colleagueToken))->toBe([]);
});
