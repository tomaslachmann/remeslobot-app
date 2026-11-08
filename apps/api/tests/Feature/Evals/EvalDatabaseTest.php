<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Evals\Kinds\Turn\World\TurnWorlds;
use Illuminate\Support\Facades\File;
use Tests\Support\Evals\EvalRuns;

/*
 * Eval sada běží jen nad vlastní databází (`ai.evals.database`) a nikdy v produkci: firmy běhů
 * v ní zůstávají a nad běžnou databází běží workery a scheduler.
 */

beforeEach(function () {
    $this->reports = EvalRuns::prepare();
});

afterEach(function () {
    File::deleteDirectory($this->reports);
});

it('nad jinou databází, než je databáze evalu, neběží a model nezavolá', function () {
    config(['ai.evals.database' => 'remeslobot_evals']);
    $fake = FakeModel::swap([Reply::withText('Ahoj')]);

    $this->artisan('evals:run')
        ->expectsOutputToContain('Eval sada běží jen nad vlastní databází remeslobot_evals (ai.evals.database), spojení pgsql míří na')
        ->assertExitCode(1);

    expect($fake->remaining())->toBe(1)
        ->and(File::exists($this->reports))->toBeFalse();
});

it('v produkci neběží ani nad databází evalu', function () {
    app()->detectEnvironment(fn () => 'production');
    $fake = FakeModel::swap([Reply::withText('Ahoj')]);

    $this->artisan('evals:run')->expectsOutputToContain('Eval sada v produkci neběží.')->assertExitCode(1);

    expect($fake->remaining())->toBe(1);
});

it('svět běhu (a s ním seed řemeslníka s ověřenou identitou) nad jinou databází nevznikne ani mimo příkaz', function () {
    config(['ai.evals.database' => 'remeslobot_evals']);

    expect(fn () => app(TurnWorlds::class)->create('Hájek podlahy'))
        ->toThrow(RuntimeException::class, 'Eval sada běží jen nad vlastní databází remeslobot_evals');
});
