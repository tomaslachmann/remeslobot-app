<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Rooms;

/*
 * Tahy a kroky jsou technické logy (ADR 0035): aplikace je čte jen v kontextu firmy, kroky
 * jen připisuje, stav tahu mění jen ve firmě a nic z toho nesmaže; maže je retenční role
 * napříč firmami (#96 bod 1).
 */

uses(CleanDatabase::class);

beforeEach(fn () => Turns::registerTestModules());

/** Firma A s jedním hotovým tahem. */
function companyWithTurn(): array
{
    [$a, $b] = Companies::two();
    FakeModel::swap([Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);
    Turns::run($a, (string) Rooms::sms($a, '+420777123456')->roomId);

    return [$a, $b];
}

it('aplikace nesmaže tah ani krok, ani ve vlastní firmě, a kroky nezmění', function () {
    [$a] = companyWithTurn();
    $inContext = fn (Closure $change) => fn () => CompanyContext::run($a->id, fn () => $change(DB::connection(Connections::LOG)), Connections::LOG);

    expect($inContext(fn ($db) => $db->table('assistant_turn_steps')->delete()))->toThrow(QueryException::class, 'permission denied')
        ->and($inContext(fn ($db) => $db->table('assistant_turns')->delete()))->toThrow(QueryException::class, 'permission denied')
        ->and($inContext(fn ($db) => $db->table('assistant_turn_steps')->update(['is_error' => true])))->toThrow(QueryException::class, 'permission denied')
        ->and(Turns::steps($a))->toBe(['model_reply', 'model_failure', 'proposal']);
});

it('stav tahu mění aplikace jen ve firmě v kontextu, jen sloupce stavu, a tah do jiné firmy nepřesune', function () {
    [$a, $b] = companyWithTurn();
    $update = fn (string $company, array $values) => CompanyContext::run($company, fn () => DB::connection(Connections::LOG)->table('assistant_turns')->update($values), Connections::LOG);

    expect($update($b->id, ['state' => 'cancelled']))->toBe(0)
        ->and(fn () => $update($a->id, ['company_id' => $b->id]))->toThrow(QueryException::class, 'permission denied')
        ->and(fn () => $update($a->id, ['subject_id' => (string) Str::uuid7()]))->toThrow(QueryException::class, 'permission denied')
        ->and(array_column(Turns::all($a), 'state'))->toBe(['done']);
});

it('na skončeném tahu se smí jednou zapsat jen znovuotevření, nic jiného se nezmění', function () {
    [$a] = companyWithTurn();
    $update = fn (array $values) => CompanyContext::run($a->id, fn () => DB::connection(Connections::LOG)->table('assistant_turns')->update($values), Connections::LOG);

    expect(fn () => $update(['state' => 'failed']))->toThrow(QueryException::class, 'už skončil')
        ->and(fn () => $update(['reopened_at' => now(), 'error' => 'jiná změna']))->toThrow(QueryException::class, 'už skončil')
        // Zrušení se na skončený tah nezapisuje: tah už odpověděl a není co zastavit.
        ->and(fn () => $update(['cancelled_at' => now()]))->toThrow(QueryException::class, 'už skončil')
        ->and($update(['reopened_at' => now()]))->toBe(1)
        ->and(fn () => $update(['reopened_at' => now()->addMinute()]))->toThrow(QueryException::class, 'už skončil')
        ->and(array_column(Turns::all($a), 'state'))->toBe(['done']);
});

it('retenční role smaže tahy a kroky napříč firmami', function () {
    [$a, $b] = companyWithTurn();
    FakeModel::swap([Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);
    Turns::run($b, (string) Rooms::sms($b, '+420777123456')->roomId);
    $retention = DB::connection(Connections::RETENTION);

    expect($retention->table('assistant_turn_steps')->where('company_id', $a->id)->delete())->toBe(3)
        ->and($retention->table('assistant_turns')->where('company_id', $a->id)->delete())->toBe(1)
        ->and(Turns::all($a))->toBe([])
        ->and(Turns::all($b))->toHaveCount(1);
});

it('na subjektu běží nejvýš jeden tah: druhý běžící databáze odmítne', function () {
    [$a] = companyWithTurn();
    [$turn] = Turns::all($a);
    $copy = fn (string $state) => CompanyContext::run($a->id, fn () => DB::connection(Connections::LOG)->table('assistant_turns')->insert([
        ...array_diff_key((array) DB::connection(Connections::LOG)->table('assistant_turns')->where('id', $turn->id)->first(), ['id' => true]),
        'id' => (string) Str::uuid7(),
        'state' => $state,
    ]), Connections::LOG);

    $copy('running');

    expect(fn () => $copy('running'))->toThrow(QueryException::class, 'assistant_turns_one_running');
});
