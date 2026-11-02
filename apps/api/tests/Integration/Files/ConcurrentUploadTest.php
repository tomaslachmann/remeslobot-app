<?php

use App\Domain\Actions\Actor;
use App\Domain\Files\Files;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\AppProcess;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;
use Tests\Support\People;

uses(CistaDatabaze::class);

it('souběžné nahrání stejného obsahu vytvoří jediný soubor a objekt', function () {
    [$company] = Firmy::dve();
    $person = People::create($company, 'Jana', '+420777123456');
    $contents = 'concurrent bytes';
    $lock = 'file_io:'.$company->id.':'.hash('sha256', $contents);
    $owner = DB::connection(Connections::OWNER);
    $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$lock]);
    $processes = [];
    try {
        $script = <<<'SCRIPT'
            Illuminate\Support\Facades\DB::statement("set application_name = 'files_concurrent'");
            echo app(App\Domain\Files\Files::class)->storeTrusted(
                App\Domain\Actions\Actor::system($argv[1]), 'concurrent bytes', 'person', $argv[2], 'communication'
            );
            SCRIPT;
        $processes[] = AppProcess::start($script, [$company->id, $person]);
        $processes[] = AppProcess::start($script, [$company->id, $person]);
        AppProcess::waitUntilBlocked('files_concurrent', 2, $processes);
    } finally {
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$lock]);
    }
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
    }
    $file = trim($processes[0]->getOutput());
    expect(trim($processes[1]->getOutput()))->toBe($file)
        ->and(CompanyContext::run($company->id, fn () => DB::table('file_objects')->count()))->toBe(1)
        ->and(CompanyContext::run($company->id, fn () => DB::table('files')->count()))->toBe(1);
    app(Files::class)->delete(Actor::system($company->id), $file);
});
