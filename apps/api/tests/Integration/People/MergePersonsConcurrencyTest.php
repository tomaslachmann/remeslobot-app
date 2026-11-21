<?php

use App\Domain\Actions\Actor;
use App\Domain\People\Actions\MergePersons;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\Connections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;

uses(CleanDatabase::class);

const MERGE_SCRIPT = <<<'PHP'
    Illuminate\Support\Facades\DB::statement("set application_name = 'person_merge_test'");
    $result = app(App\Domain\Actions\Actions::class)->run(
        App\Domain\Actions\Actor::tradesman($argv[1], '0190a000-0000-7000-8000-000000000001'),
        new App\Domain\People\Actions\MergePersons($argv[2], $argv[3]),
    );
    echo json_encode(['outcome' => $result->outcome->value, 'code' => $result->data['code'] ?? null]);
    PHP;

it('dvě souběžná sloučení téhož člověka skončí jedním výsledkem, druhé se odmítne jako už sloučený', function () {
    [$company] = Companies::two();
    $from = People::create($company, 'Jana H.', '+420777000111');
    $targets = [People::create($company, 'Jana Horáková', '+420777000222'), People::create($company, 'Horáková', '+420777000333')];
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];

    try {
        // Zámek řádku pustí obě sloučení až k zámku sloučeného člověka a tam je obě zastaví.
        $owner->select('select id from persons where id = ? for update', [$from]);
        foreach ($targets as $target) {
            $processes[] = AppProcess::start(MERGE_SCRIPT, [$company->id, $from, $target]);
        }
        AppProcess::waitUntilBlocked('person_merge_test', 2, $processes);
    } finally {
        $owner->rollBack();
    }

    $outcomes = [];
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));
        $outcomes[] = json_decode($process->getOutput(), true);
    }
    usort($outcomes, fn (array $first, array $second) => $first['outcome'] <=> $second['outcome']);
    $merges = $owner->table('person_merges')->get(['from_person_id', 'into_person_id']);

    expect($outcomes)->toBe([['outcome' => 'ok', 'code' => null], ['outcome' => 'rejected', 'code' => 'person_already_merged']])
        ->and($merges)->toHaveCount(1)
        ->and($merges[0]->from_person_id)->toBe($from)
        ->and($owner->table('person_identifiers')->where('value_normalized', '+420777000111')->value('person_id'))->toBe($merges[0]->into_person_id)
        ->and($owner->table('domain_events')->where('type', 'person.merged')->count())->toBe(1);
});

it('sloučení čeká na výhradní zámek nastavení odchozích zpráv, jako přiřazení místnosti', function () {
    [$company] = Companies::two();
    $from = People::create($company, 'Jana H.', '+420777000111');
    $into = People::create($company, 'Jana Horáková', '+420777000222');
    $lock = TransactionLock::key('outbound_settings', $company->id);

    // Druhé spojení drží výhradní zámek, jako by souběžně uvolňovalo zdržené zprávy (#477).
    DB::connection(Connections::OWNER)->select('select pg_advisory_lock(hashtextextended(?, 0))', [$lock]);
    DB::statement("set lock_timeout = '200ms'");
    try {
        expect(fn () => CompanyActions::run($company, new MergePersons($from, $into), actor: Actor::tradesman($company->id, '0190a000-0000-7000-8000-000000000001')))
            ->toThrow(QueryException::class, 'lock timeout');
    } finally {
        DB::statement('reset lock_timeout');
        DB::connection(Connections::OWNER)->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$lock]);
    }

    expect(People::count($company, 'person_merges'))->toBe(0);
});

it('lidi zamyká v pořadí podle ID, ne podle toho, kdo se do koho slučuje', function () {
    [$company] = Companies::two();
    $ids = [People::create($company, 'Jana H.', '+420777000111'), People::create($company, 'Jana Horáková', '+420777000222')];
    sort($ids, SORT_STRING);
    [$lower, $higher] = $ids;
    config(['database.connections.owner_probe' => config('database.connections.'.Connections::OWNER)]);
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();

    try {
        // Sloučení vyššího ID do nižšího: zámek nižšího musí vzít dřív, než se zastaví na vyšším.
        $owner->select('select id from persons where id = ? for update', [$higher]);
        $process = AppProcess::start(MERGE_SCRIPT, [$company->id, $higher, $lower]);
        AppProcess::waitUntilBlocked('person_merge_test', 1, [$process]);
        $probe = DB::connection('owner_probe');
        $probe->beginTransaction();
        try {
            expect(fn () => $probe->select('select id from persons where id = ? for update nowait', [$lower]))->toThrow(QueryException::class, 'could not obtain lock');
        } finally {
            $probe->rollBack();
        }
    } finally {
        $owner->rollBack();
        DB::purge('owner_probe');
    }

    $process->wait();
    expect($process->isSuccessful())->toBeTrue(AppProcess::output($process))
        ->and(json_decode($process->getOutput(), true))->toBe(['outcome' => 'ok', 'code' => null]);
});
