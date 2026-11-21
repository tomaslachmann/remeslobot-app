<?php

use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\People;

uses(CleanDatabase::class);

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
        $script = <<<'PHP'
            Illuminate\Support\Facades\DB::statement("set application_name = 'person_merge_test'");
            $result = app(App\Domain\Actions\Actions::class)->run(
                App\Domain\Actions\Actor::tradesman($argv[1], '0190a000-0000-7000-8000-000000000001'),
                new App\Domain\People\Actions\MergePersons($argv[2], $argv[3]),
            );
            echo json_encode(['outcome' => $result->outcome->value, 'code' => $result->data['code'] ?? null]);
            PHP;
        foreach ($targets as $target) {
            $processes[] = AppProcess::start($script, [$company->id, $from, $target]);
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
