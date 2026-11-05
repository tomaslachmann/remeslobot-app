<?php

use App\Domain\Actions\Actor;
use App\Domain\Files\Files;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Files\FileFixtures;
use Tests\Support\People;

uses(CleanDatabase::class);

it('souběžné nahrání stejného obsahu vytvoří jediný soubor a objekt', function () {
    FileFixtures::bindRetention();
    [$company] = Companies::two();
    $person = People::create($company, 'Jana', '+420777123456');
    $contents = FileFixtures::png('concurrent');
    $lock = TransactionLock::key('file_io', $company->id.':'.hash('sha256', $contents));
    $owner = DB::connection(Connections::OWNER);
    $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$lock]);
    $processes = [];
    try {
        $script = <<<'SCRIPT'
            Illuminate\Support\Facades\DB::statement("set application_name = 'files_concurrent'");
            Tests\Support\Files\FileFixtures::bindRetention();
            echo app(App\Domain\Files\Files::class)->storeTrusted(
                App\Domain\Actions\Actor::system($argv[1]), Tests\Support\Files\FileFixtures::stream(Tests\Support\Files\FileFixtures::png('concurrent')), 'person', $argv[2], 'communication'
            );
            SCRIPT;
        $processes[] = AppProcess::start($script, [$company->id, $person], ['FILE_STORAGE_ROOT' => (string) config('files.root')]);
        $processes[] = AppProcess::start($script, [$company->id, $person], ['FILE_STORAGE_ROOT' => (string) config('files.root')]);
        AppProcess::waitUntilBlocked('files_concurrent', 2, $processes);
    } finally {
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$lock]);
    }
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));
    }
    $file = trim($processes[0]->getOutput());
    expect(trim($processes[1]->getOutput()))->toBe($file)
        ->and(CompanyContext::run($company->id, fn () => DB::table('file_objects')->count()))->toBe(1)
        ->and(CompanyContext::run($company->id, fn () => DB::table('files')->count()))->toBe(1);
    app(Files::class)->delete(Actor::system($company->id), $file);
});
