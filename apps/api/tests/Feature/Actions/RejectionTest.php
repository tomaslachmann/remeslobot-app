<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Actions\Outcome;
use App\Domain\Company\Membership;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\RejectAfterWrite;
use Tests\Support\CheckConstraints;
use Tests\Support\Companies;

it('odmítnutí akcí vrátí kód důvodu a data, text v reason, a nic nezapíše kromě záznamu příkazu', function () {
    [$a] = Companies::two();
    $user = Companies::user();

    $result = app(Actions::class)->run(Actor::system($a->id), new RejectAfterWrite($user->id), 'klic-odmitnuti');

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data)->toEqual(['code' => 'test_rejected', 'detail' => 7])
        ->and($result->reason)->toBe('Odmítnuto testem.')
        ->and($result->replayed)->toBeFalse()
        ->and(CompanyContext::run($a->id, fn () => Membership::query()->count()))->toBe(0)
        ->and(CompanyContext::run($a->id, fn () => DB::table('action_invocations')->where('id', $result->invocationId)->value('outcome')))->toBe('rejected');
});

it('po odmítnutí jde stejný příkaz pod stejným klíčem znovu, jiný vstup ne', function () {
    [$a] = Companies::two();
    $user = Companies::user();
    $run = fn (int $detail) => app(Actions::class)->run(Actor::system($a->id), new RejectAfterWrite($user->id, $detail), 'klic-odmitnuti');

    $first = $run(7);
    $again = $run(7);

    expect($again->outcome)->toBe(Outcome::Rejected)
        ->and($again->invocationId)->not->toBe($first->invocationId)
        ->and(fn () => $run(8))->toThrow(IdempotencyKeyConflict::class);
});

it('výsledky příkazu v kódu a CHECK v databázi mají stejné hodnoty', function () {
    expect(CheckConstraints::values('action_invocations_outcome_check'))->toEqualCanonicalizing(array_column(Outcome::cases(), 'value'));
});
