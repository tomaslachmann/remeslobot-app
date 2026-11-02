<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Actions\AddMember;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;

uses(CistaDatabaze::class);

it('souběžné přijetí stejného pozvání zapíše jedinou událost', function () {
    [$company] = Firmy::dve();
    $user = Firmy::user();
    $invitation = app(Actions::class)->run(Actor::system($company->id), new AddMember($user->id, 'member'));
    $membershipId = $invitation->data['membership_id'];
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];

    try {
        // Zámek umožní oběma požadavkům přečíst pending a pak zastaví jejich UPDATE.
        $owner->select('select id from memberships where id = ? for update', [$membershipId]);
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            Illuminate\Support\Facades\DB::statement("set application_name = 'membership_acceptance_test'");
            App\Support\Tenancy\UserContext::run($argv[2], fn () => app(App\Domain\Actions\Actions::class)->run(
                App\Domain\Actions\Actor::tradesman($argv[1], $argv[2]),
                new App\Domain\Company\Actions\AcceptMembership($argv[3]),
            ));
            PHP;
        for ($i = 0; $i < 2; $i++) {
            $process = new Process([PHP_BINARY, '-r', $script, $company->id, $user->id, $membershipId], base_path(), [
                'APP_ENV' => 'testing', 'DB_DATABASE' => 'remeslobot_test', 'DB_URL' => '',
                'DB_OWNER_URL' => '', 'DB_RETENTION_URL' => '',
            ]);
            $process->start();
            $processes[] = $process;
        }
        $deadline = microtime(true) + 10;
        do {
            $owner->statement('select pg_stat_clear_snapshot()');
            $blocked = (int) $owner->scalar("select count(*) from pg_stat_activity where application_name = 'membership_acceptance_test' and wait_event_type = 'Lock'");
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
        expect($blocked)->toBe(2, 'Oba požadavky musí současně čekat na zámek členství.');
    } finally {
        $owner->rollBack();
    }

    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
    }
    expect($owner->table('memberships')->where('id', $membershipId)->value('state'))->toBe('active')
        ->and($owner->table('domain_events')->where('aggregate_id', $membershipId)->where('type', 'member.accepted')->count())->toBe(1);
});
