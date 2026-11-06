<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Calendar\Actions\SetCalendarSettings;
use App\Domain\Company\Actions\ConfirmCompanyDetails;
use App\Domain\Company\Actions\RenameCompany;
use App\Domain\Company\Company;
use App\Http\Responses\ActionFailure;
use Tests\Support\Companies;

/*
 * Text 409 (#355): klient dostane u každého konfliktu obecný český text, ať konflikt vznikl
 * kdekoli a ať jde o první pokus, nebo o opakování se stejným idempotenčním klíčem. Který agregát
 * a jaká verze, zůstává v důvodu uloženém v záznamu příkazu.
 */

const CONFLICT_BODY = ['code' => 'conflict', 'message' => 'Údaje se mezitím změnily. Načti je znovu a zkus to ještě jednou.'];

it('opakovaný konflikt se stejným klíčem vrátí obecný text a záznam příkazu si nechá detail', function () {
    [$company] = Companies::two();
    $actor = Actor::system($company->id);
    $actions = app(Actions::class);
    $actions->run($actor, new RenameCompany('Hájek a syn', expectedVersion: 1));
    $stale = new RenameCompany('Zastaralé', expectedVersion: 1);
    $first = $actions->run($actor, $stale, 'conflict-replay');

    $replay = $actions->run($actor, $stale, 'conflict-replay');
    $response = ActionFailure::from($stale, $replay);

    expect($replay->replayed)->toBeTrue()
        ->and($replay->invocationId)->toBe($first->invocationId)
        ->and($replay->reason)->toBe(Company::class." {$company->id} má jinou verzi než 1.")
        ->and($response->status())->toBe(409)
        ->and($response->getData(true))->toBe(CONFLICT_BODY);
});

it('konflikt nastavení kalendáře vrátí stejný obecný text', function () {
    [$company] = Companies::two();
    $actor = Actor::system($company->id);
    $actions = app(Actions::class);
    $actions->run($actor, new SetCalendarSettings([1 => [['08:00', '10:00']]], 30, null));
    $actions->run($actor, new SetCalendarSettings([1 => [['09:00', '11:00']]], 30, 1));
    $stale = new SetCalendarSettings([1 => [['10:00', '12:00']]], 30, 1);

    $result = $actions->run($actor, $stale);
    $response = ActionFailure::from($stale, $result);

    expect($result->outcome)->toBe(Outcome::Conflict)
        ->and($result->reason)->toBe('Nastavení kalendáře má jinou verzi.')
        ->and($response->status())->toBe(409)
        ->and($response->getData(true))->toBe(CONFLICT_BODY);
});

it('přehrání 409 připouští jen přehrávaný konflikt akce s verzí', function () {
    $response = ActionFailure::replayed(ConfirmCompanyDetails::class, new Result(Outcome::Conflict, 'id', replayed: true));

    expect($response->getStatusCode())->toBe(409)
        ->and($response->getData(true))->toBe(CONFLICT_BODY)
        ->and(fn () => ActionFailure::replayed(ConfirmCompanyDetails::class, new Result(Outcome::Rejected, 'id', replayed: true)))
        ->toThrow(LogicException::class)
        ->and(fn () => ActionFailure::replayed(ConfirmCompanyDetails::class, new Result(Outcome::Conflict, 'id')))
        ->toThrow(LogicException::class);
});
