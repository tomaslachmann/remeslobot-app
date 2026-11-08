<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Evals\Running\Isolation\EvalDatabase;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\Evals\EvalRuns;

/*
 * Pojistka databáze evalu hlídá každé spojení, kterým eval zapisuje, i záznam volání modelu
 * (`pgsql_log`). Tady, ne ve Feature: tam je `pgsql_log` v obalující transakci testu a jiná
 * databáze by ji rozbila.
 */

beforeEach(function () {
    $this->reports = EvalRuns::prepare();
});

afterEach(function () {
    File::deleteDirectory($this->reports);
    DB::purge(Connections::LOG);
});

/** Spojení záznamu volání modelu (`pgsql_log`) přesměruje na jinou databázi. */
function logConnectionTo(string $database): void
{
    config(['database.connections.'.Connections::LOG.'.database' => $database]);
    DB::purge(Connections::LOG);
}

it('záznam volání modelu míří jinam než do databáze evalu: eval neběží a model nezavolá', function () {
    logConnectionTo('postgres');
    $fake = FakeModel::swap([Reply::withText('Ahoj')]);

    $this->artisan('evals:run')->expectsOutputToContain('spojení pgsql_log míří na postgres')->assertExitCode(1);

    expect($fake->remaining())->toBe(1)
        ->and(File::exists($this->reports))->toBeFalse();
});

it('chybějící databázi evalu (starý svazek) nahlásí s návodem, ne holou výjimkou', function () {
    logConnectionTo('remeslobot_evals_chybi');
    $fake = FakeModel::swap([Reply::withText('Ahoj')]);

    $this->artisan('evals:run')->expectsOutputToContain('Spojení pgsql_log se k databázi nepřipojí')->assertExitCode(1);

    expect($fake->remaining())->toBe(1)
        ->and(app(EvalDatabase::class)->refusal())
        ->toContain('database "remeslobot_evals_chybi" does not exist')
        ->toContain('založ ji jednou ručně podle apps/api/evals/README.md');
});
