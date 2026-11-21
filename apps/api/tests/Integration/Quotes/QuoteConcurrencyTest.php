<?php

use App\Domain\Quotes\Actions\SendQuote;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Quotes;

uses(CleanDatabase::class);

it('dvě souběžné editace odeslané nabídky vytvoří jen jednu další verzi a druhá dostane konflikt', function () {
    $company = Companies::create('Hájek');
    $id = Quotes::create($company);
    CompanyActions::run($company, new SendQuote($id, 1));
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];
    try {
        $owner->select('select id from quotes where id = ? for no key update', [$id]);
        $script = <<<'PHP'
            Illuminate\Support\Facades\DB::statement("set application_name = 'quote_edit_race'");
            echo app(App\Domain\Actions\Actions::class)->run(
                App\Domain\Actions\Actor::system($argv[1]),
                new App\Domain\Quotes\Actions\EditQuote($argv[2], 2, Tests\Support\Quotes::content('Opravená nabídka')),
            )->outcome->value;
            PHP;
        $processes[] = AppProcess::start($script, [$company->id, $id]);
        $processes[] = AppProcess::start($script, [$company->id, $id]);
        AppProcess::waitUntilBlocked('quote_edit_race', 2, $processes);
    } finally {
        $owner->rollBack();
    }
    $outcomes = [];
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));
        $outcomes[] = $process->getOutput();
    }
    expect($outcomes)->toEqualCanonicalizing(['ok', 'conflict'])
        ->and(CompanyActions::count($company, 'quote_revisions'))->toBe(2)
        ->and(Quotes::revision($company, $id)->revision_no)->toBe(2);
});

it('zápis položky rozběhnutý během odesílání po commitu odeslání neprojde', function () {
    $company = Companies::create('Hájek');
    $id = Quotes::create($company);
    $revision = Quotes::revision($company, $id)->id;
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    try {
        // Druhé spojení právě fixuje verzi, ale ještě necommitlo.
        $owner->update('update quote_revisions set sent_at = now() where id = ?', [$revision]);
        $script = <<<'PHP'
            Illuminate\Support\Facades\DB::statement("set application_name = 'quote_line_race'");
            try {
                app(App\Domain\Actions\Actions::class)->run(
                    App\Domain\Actions\Actor::system($argv[1]),
                    new Tests\Support\Actions\RunStatement('update quote_lines set name = ? where revision_id = ?', ['Pozdní změna', $argv[2]]),
                );
                echo 'changed';
            } catch (Illuminate\Database\QueryException $error) {
                echo str_contains($error->getMessage(), 'sent_quote_lines_are_immutable') ? 'immutable' : throw $error;
            }
            PHP;
        $process = AppProcess::start($script, [$company->id, $revision]);
        AppProcess::waitUntilBlocked('quote_line_race', 1, [$process]);
        $owner->commit();
    } finally {
        if ($owner->transactionLevel() > 0) {
            $owner->rollBack();
        }
    }
    $process->wait();
    expect($process->isSuccessful())->toBeTrue(AppProcess::output($process))
        ->and($process->getOutput())->toBe('immutable')
        ->and(Quotes::lines($company, $id)[0]['name'])->toBe('Pokládka vinylu');
});
