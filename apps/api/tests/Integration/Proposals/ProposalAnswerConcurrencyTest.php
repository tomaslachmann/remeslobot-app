<?php

use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;

uses(CleanDatabase::class);

beforeEach(fn () => Proposals::registerTestModules());

it('když dva telefony odpoví souběžně, první vyhraje a druhý dostane „už vyřízeno“', function () {
    [$company] = Companies::two();
    $approval = Proposals::approval($company, Proposals::room($company));
    $user = Proposals::tradesman($company);
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];

    try {
        // Zámek řádku pustí oba telefony až k podmíněnému UPDATE a tam je zastaví.
        $owner->select('select id from proposals where id = ? for update', [$approval]);
        $script = <<<'PHP'
            Illuminate\Support\Facades\DB::statement("set application_name = 'proposal_answer_test'");
            $result = app(App\Domain\Proposals\Proposals::class)->answer(
                App\Domain\Actions\Actor::tradesman($argv[1], $argv[2]), $argv[3], ['decision' => $argv[4]], $argv[5],
            );
            echo json_encode(['outcome' => $result->outcome->value, 'code' => $result->data['code'] ?? null, 'reason' => $result->reason]);
            PHP;
        foreach (['approve', 'decline'] as $i => $decision) {
            $processes[] = AppProcess::start($script, [$company->id, $user, $approval, $decision, "phone-{$i}"]);
        }
        // Oba telefony musí současně čekat na zámek návrhu.
        AppProcess::waitUntilBlocked('proposal_answer_test', 2, $processes);
    } finally {
        $owner->rollBack();
    }

    $results = [];
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));
        $results[] = json_decode($process->getOutput(), true);
    }
    $outcomes = array_column($results, 'outcome');
    sort($outcomes);

    expect($outcomes)->toBe(['ok', 'rejected'])
        ->and(array_values(array_filter(array_column($results, 'code'))))->toBe(['already_decided'])
        ->and(array_values(array_filter(array_column($results, 'reason'))))->toBe(['Už vyřízeno.'])
        ->and($owner->table('domain_events')->where('aggregate_id', $approval)->where('type', 'proposal.answered')->count())->toBe(1)
        ->and($owner->table('proposals')->where('id', $approval)->value('version'))->toBe(2);
});
