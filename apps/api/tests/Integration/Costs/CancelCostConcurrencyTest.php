<?php

use App\Domain\Costs\Actions\CancelCost;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\AppProcess;
use Tests\Support\Assistant\ReceiptTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;

/*
 * Zrušení nákladu čte náklad pod zámkem řádku (#1544, review L5): souběžné zrušení téhož nákladu, které řádek
 * drželo, nezapíše druhou událost `cost.cancelled`. Vzor čekání na zámek je z `CostReceiptActionsTest`.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

it('zrušení čeká na zámek řádku a po souběžném zrušení nic nezmění ani nezapíše', function () {
    $turns = ReceiptTurns::install();
    $cost = $turns->spoken(38000, 'parkování');
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();

    try {
        $owner->table('costs')->where('id', $cost)->lockForUpdate()->first();
        $process = cancelCostProcess($turns->scene->company->id, $turns->scene->workerId, $cost);
        AppProcess::waitUntil(
            fn (): bool => AppProcess::sessions('cancel_cost_test', "wait_event_type = 'Lock' and query like '%for update%'") === 1,
            [$process],
            'Zrušení musí před rozhodnutím čekat na zámek řádku nákladu.',
            // Lhůta, ne čekání bez konce: bez zámku by proces visel na zámku UPDATE a test by se nedočkal.
            seconds: 30,
        );
        $owner->table('costs')->where('id', $cost)->update(['cancelled_at' => now()]);
        $owner->commit();
    } catch (Throwable $e) {
        $owner->rollBack();

        throw $e;
    }

    $process->wait();
    expect($process->isSuccessful())->toBeTrue(AppProcess::output($process))
        ->and(trim($process->getOutput()))->toBe(CancelCost::UNCHANGED)
        ->and(CompanyActions::events($turns->scene->company, 'cost.cancelled'))->toBe([])
        ->and(CompanyContext::run($turns->scene->company->id, fn () => DB::table('costs')->where('id', $cost)->value('cancelled_at')))->not->toBeNull();
});

/** Zrušení nákladu v samostatném procesu; vypíše výsledek akce. */
function cancelCostProcess(string $company, string $worker, string $cost): Process
{
    $script = <<<'PHP'
        Illuminate\Support\Facades\DB::statement("set application_name = 'cancel_cost_test'");
        $result = app(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::tradesman($argv[1], $argv[2]), new App\Domain\Costs\Actions\CancelCost($argv[3]));
        echo $result->data['outcome'] ?? $result->reason;
        PHP;

    return AppProcess::start($script, [$company, $worker, $cost]);
}
