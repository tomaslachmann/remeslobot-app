<?php

use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;

uses(CleanDatabase::class);

it('křížené vnořené klíče se odmítnou před deadlockem a oba pokusy se vrátí', function () {
    [$company] = Companies::two();
    $owner = DB::connection(Connections::OWNER);
    $barrier = 'nested-cross-keys-'.$company->id;
    $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$barrier]);
    $processes = [];
    try {
        $script = <<<'PHP'
            Illuminate\Support\Facades\DB::statement("set application_name = 'nested_cross_keys'");
            try {
                app(App\Domain\Actions\Actions::class)->run(
                    App\Domain\Actions\Actor::system($argv[1]),
                    new Tests\Support\Actions\CrossKeyAction($argv[3], $argv[4]),
                    $argv[2],
                );
                echo 'unexpected-success';
            } catch (LogicException $e) {
                echo str_contains($e->getMessage(), 'Vnořen') ? 'blocked' : 'wrong-error';
            }
            PHP;
        $processes[] = AppProcess::start($script, [$company->id, 'k1', 'k2', $barrier]);
        $processes[] = AppProcess::start($script, [$company->id, 'k2', 'k1', $barrier]);
        AppProcess::waitUntilBlocked('nested_cross_keys', 2, $processes);
    } finally {
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$barrier]);
    }
    foreach ($processes as $process) {
        $process->wait();
    }
    foreach ($processes as $process) {
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process))
            ->and(trim($process->getOutput()))->toBe('blocked');
    }
    expect($owner->table('action_invocations')->where('company_id', $company->id)->whereIn('idempotency_key', ['k1', 'k2'])->count())->toBe(0);
});
