<?php

use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;
use Tests\Support\Proposals;

uses(CistaDatabaze::class);

beforeEach(fn () => Proposals::registerTestModules());

it('když dva telefony odpoví souběžně, první vyhraje a druhý dostane „už vyřízeno“', function () {
    [$company] = Firmy::dve();
    $approval = Proposals::approval($company, Proposals::room($company));
    $user = Proposals::tradesman($company);
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];

    try {
        // Zámek řádku pustí oba telefony až k podmíněnému UPDATE a tam je zastaví.
        $owner->select('select id from proposals where id = ? for update', [$approval]);
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            Illuminate\Support\Facades\DB::statement("set application_name = 'proposal_answer_test'");
            $result = app(App\Domain\Proposals\Proposals::class)->answer(
                App\Domain\Actions\Actor::tradesman($argv[1], $argv[2]), $argv[3], ['decision' => $argv[4]], $argv[5],
            );
            echo json_encode(['outcome' => $result->outcome->value, 'code' => $result->data['code'] ?? null, 'reason' => $result->reason]);
            PHP;
        foreach (['approve', 'decline'] as $i => $decision) {
            $process = new Process([PHP_BINARY, '-r', $script, $company->id, $user, $approval, $decision, "phone-{$i}"], base_path(), [
                'APP_ENV' => 'testing', 'DB_DATABASE' => 'remeslobot_test', 'DB_URL' => '',
                'DB_OWNER_URL' => '', 'DB_RETENTION_URL' => '',
            ]);
            $process->start();
            $processes[] = $process;
        }
        $deadline = microtime(true) + 10;
        do {
            $owner->statement('select pg_stat_clear_snapshot()');
            $blocked = (int) $owner->scalar("select count(*) from pg_stat_activity where application_name = 'proposal_answer_test' and wait_event_type = 'Lock'");
            if ($blocked === 2) {
                break;
            }
            foreach ($processes as $process) {
                if (! $process->isRunning()) {
                    throw new RuntimeException('Souběžný proces skončil před zámkem: '.$process->getOutput().$process->getErrorOutput());
                }
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        expect($blocked)->toBe(2, 'Oba telefony musí současně čekat na zámek návrhu.');
    } finally {
        $owner->rollBack();
    }

    $results = [];
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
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
