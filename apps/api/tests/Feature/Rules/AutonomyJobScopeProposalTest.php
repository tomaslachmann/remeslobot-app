<?php

use App\Domain\Rules\Kinds\Autonomy\AutonomyKind;
use App\Domain\Rules\Scopes\Job\JobScopeType;
use App\Domain\Rules\Scopes\Person\PersonScopeType;

/*
 * Co Bára z věty o samostatnosti na zakázce navrhne (#2537, ADR 0051 scénář 15): „zeptej se“ ano, povolení jen pro
 * jednu zakázku ne. Úkon z brány zakázku nenese a povolení užšího rozsahu by nepoužil, takže by se ptala dál.
 */

it('na zakázce jde z věty navrhnout jen „zeptej se“; na člověku každá úroveň', function (string $scope, string $level, bool $proposable) {
    $reason = app(AutonomyKind::class)->unproposable(['level' => $level, 'area' => 'messages'], app($scope));

    expect($reason === null)->toBe($proposable)
        ->and($reason ?? AutonomyKind::ALLOW_ON_JOB)->toBe(AutonomyKind::ALLOW_ON_JOB);
})->with([
    'zakázka, „zeptej se“' => [JobScopeType::class, 'ask', true],
    'zakázka, „dej vědět“' => [JobScopeType::class, 'do_and_tell', false],
    'zakázka, „sama“' => [JobScopeType::class, 'alone', false],
    'člověk, „dej vědět“' => [PersonScopeType::class, 'do_and_tell', true],
]);
