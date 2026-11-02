<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Actions\Outcome;
use App\Domain\Company\Membership;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\RejectAfterWrite;
use Tests\Support\Firmy;

it('odmítnutí akcí vrátí kód důvodu a data, text v reason, a nic nezapíše kromě záznamu příkazu', function () {
    [$a] = Firmy::dve();
    $user = User::factory()->create();

    $vysledek = app(Actions::class)->run(Actor::system($a->id), new RejectAfterWrite($user->id), 'klic-odmitnuti');

    expect($vysledek->outcome)->toBe(Outcome::Rejected)
        ->and($vysledek->data)->toEqual(['code' => 'test_rejected', 'detail' => 7])
        ->and($vysledek->reason)->toBe('Odmítnuto testem.')
        ->and($vysledek->replayed)->toBeFalse()
        ->and(CompanyContext::run($a->id, fn () => Membership::query()->count()))->toBe(0)
        ->and(CompanyContext::run($a->id, fn () => DB::table('action_invocations')->where('id', $vysledek->invocationId)->value('outcome')))->toBe('rejected');
});

it('po odmítnutí jde stejný příkaz pod stejným klíčem znovu, jiný vstup ne', function () {
    [$a] = Firmy::dve();
    $user = User::factory()->create();
    $run = fn (int $detail) => app(Actions::class)->run(Actor::system($a->id), new RejectAfterWrite($user->id, $detail), 'klic-odmitnuti');

    $prvni = $run(7);
    $znovu = $run(7);

    expect($znovu->outcome)->toBe(Outcome::Rejected)
        ->and($znovu->invocationId)->not->toBe($prvni->invocationId)
        ->and(fn () => $run(8))->toThrow(IdempotencyKeyConflict::class);
});

it('výsledky příkazu v kódu a CHECK v databázi mají stejné hodnoty', function () {
    $check = (string) DB::scalar("select pg_get_constraintdef(oid) from pg_constraint where conname = 'action_invocations_outcome_check'");
    preg_match_all("/'([^']+)'/", $check, $values);

    expect($values[1])->toEqualCanonicalizing(array_column(Outcome::cases(), 'value'));
});
