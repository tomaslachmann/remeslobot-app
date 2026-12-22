<?php

use App\Domain\Actions\Actor;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\DraftRevisions;
use Tests\Support\Proposals;

uses(CleanDatabase::class);

/*
 * Volba „jen náklad“ uložená souběžně se zápisem konceptu (#1466, review #2180 L6): zápis položky z nákladu čeká na
 * zámek řádku nákladu a volbu čte až pod ním, takže položka z nákladu, který řemeslník mezitím nechal jen jako náklad,
 * neprojde. Druhé spojení drží nepotvrzenou volbu, dokud na ni úprava konceptu nečeká.
 */
const COST_ONLY_RACE_SCRIPT = <<<'PHP'
    Illuminate\Support\Facades\DB::statement("set application_name = 'cost_only_race'");
    $line = new App\Domain\Documents\Drafts\DraftLine('Materiál', '1', App\Domain\Units\Unit::LumpSum, 90000, null, 'said', null, false, $argv[3], null);
    $result = Tests\Support\Documents\DraftRevisions::revise(Tests\Support\Companies::find($argv[1]), $argv[2], 1, [$line]);
    echo $result->ok() ? 'ok' : $result->rejectionCode('none');
    PHP;

it('volba „jen náklad“ uložená mezi čtením a zápisem konceptu: položka z nákladu se odmítne a koncept zůstane prázdný', function () {
    $company = Companies::create('Hájek podlahy');
    $job = DocumentDrafts::job($company);
    $draft = DocumentDrafts::create($company, job: $job);
    $cost = CompanyActions::string(CompanyActions::run($company, new RecordCost(CostOrigin::Spoken, null, $job, null, '2026-11-20', 84460, 'CZK', null, [], 'Materiál na dlažbu'), actor: Actor::tradesman($company->id, Proposals::tradesman($company)))->data['cost_id'] ?? null, 'Náklad se nezapsal.');
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    try {
        $owner->table('costs')->where('id', $cost)->update(['cost_only' => true]);
        $process = AppProcess::start(COST_ONLY_RACE_SCRIPT, [$company->id, $draft, $cost]);
        AppProcess::waitUntilBlocked('cost_only_race', 1, [$process]);
        $owner->commit();
    } finally {
        if ($owner->transactionLevel() > 0) {
            $owner->rollBack();
        }
    }
    $process->wait();

    expect($process->isSuccessful())->toBeTrue(AppProcess::output($process))
        ->and($process->getOutput())->toBe('cost_only')
        ->and(DraftRevisions::stored($company, $draft))->toBe([]);
});
