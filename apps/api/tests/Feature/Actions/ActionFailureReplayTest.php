<?php

use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Company\Actions\ConfirmCompanyDetails;
use App\Http\Responses\ActionFailure;

it('přehrání 409 připouští jen přehrávaný konflikt akce s verzí', function () {
    $conflict = new Result(Outcome::Conflict, 'id', replayed: true);
    $response = ActionFailure::replayed(ConfirmCompanyDetails::class, $conflict);
    expect($response->getStatusCode())->toBe(409)
        ->and($response->getData(true))->toBe(['code' => 'conflict', 'message' => ActionFailure::CONFLICT_MESSAGE]);

    expect(fn () => ActionFailure::replayed(ConfirmCompanyDetails::class, new Result(Outcome::Rejected, 'id', replayed: true)))
        ->toThrow(LogicException::class)
        ->and(fn () => ActionFailure::replayed(ConfirmCompanyDetails::class, new Result(Outcome::Conflict, 'id')))
        ->toThrow(LogicException::class);
});
