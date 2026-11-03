<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Company\Actions\AddMember;
use Illuminate\Support\Str;
use Tests\Support\Firmy;
use Tests\Support\Risk\CommitToCustomer;
use Tests\Support\Risk\RemoveMembership;
use Tests\Support\Risk\RiskActions;

/*
 * Parťák jedná jen za aktivního člena firmy (#212): `Actions::run` to ověří u každé akce parťáka
 * za uživatele, protože tah běží asynchronně a člena mohli mezitím odebrat.
 */

it('parťák za uživatele, který není aktivním členem firmy, nic neprovede: not_a_member', function (Closure $user) {
    $a = Firmy::vytvor('Hájek podlahy');
    RiskActions::$executed = [];

    $result = app(Actions::class)->run(Actor::assistantFor($a->id, $user($a)), new CommitToCustomer);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'] ?? null)->toBe('not_a_member')
        ->and(RiskActions::$executed)->toBe([]);
})->with([
    'náhodné UUID' => [fn () => (string) Str::uuid7()],
    'pozvaný, ještě nepřijal' => [function ($a) {
        $user = Firmy::user();
        app(Actions::class)->run(Actor::system($a->id), new AddMember($user->id, 'member'));

        return $user->id;
    }],
    'odebraný člen' => [function ($a) {
        $user = Firmy::user();
        Firmy::clen($a, $user, 'member');
        app(Actions::class)->run(Actor::system($a->id), new RemoveMembership($user->id));

        return $user->id;
    }],
]);

it('parťák za aktivního člena firmy akci provede', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    $user = Firmy::user();
    Firmy::clen($a, $user, 'member');
    RiskActions::$executed = [];

    expect(app(Actions::class)->run(Actor::assistantFor($a->id, $user->id), new CommitToCustomer)->ok())->toBeTrue()
        ->and(RiskActions::$executed)->toBe([CommitToCustomer::class]);
});
