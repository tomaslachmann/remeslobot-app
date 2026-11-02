<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Calendar\Actions\SetCalendarSettings;
use App\Domain\Calendar\Actions\SetMemberWorkingHours;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;

uses(CistaDatabaze::class);

it('dvě současné změny téže verze skončí jedním zápisem a jedním konfliktem', function () {
    [$company] = Firmy::dve();
    app(Actions::class)->run(Actor::system($company->id), new SetCalendarSettings([1 => [['08:00', '10:00']]], 30, null));
    $owner = DB::connection(Connections::OWNER);
    $key = TransactionLock::key('calendar_settings', $company->id);
    $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$key]);
    $processes = [];
    try {
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            Illuminate\Support\Facades\DB::statement("set application_name = 'calendar_version_test'");
            $result = app(App\Domain\Actions\Actions::class)->run(
                App\Domain\Actions\Actor::system($argv[1]),
                new App\Domain\Calendar\Actions\SetCalendarSettings([1 => [[$argv[2], '12:00']]], 30, 1),
            );
            echo $result->outcome->value;
            PHP;
        foreach (['09:00', '10:00'] as $start) {
            $process = new Process([PHP_BINARY, '-r', $script, $company->id, $start], base_path(), [
                'APP_ENV' => 'testing', 'DB_DATABASE' => 'remeslobot_test', 'DB_URL' => '',
                'DB_OWNER_URL' => '', 'DB_RETENTION_URL' => '',
            ]);
            $process->start();
            $processes[] = $process;
        }
        $deadline = microtime(true) + 10;
        do {
            $owner->statement('select pg_stat_clear_snapshot()');
            $blocked = (int) $owner->scalar("select count(*) from pg_stat_activity where application_name = 'calendar_version_test' and wait_event_type = 'Lock'");
            if ($blocked === 2) {
                break;
            }
            foreach ($processes as $process) {
                if (! $process->isRunning()) {
                    throw new RuntimeException('Proces skončil před zámkem: '.$process->getOutput().$process->getErrorOutput());
                }
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        expect($blocked)->toBe(2);
    } finally {
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$key]);
    }
    $outcomes = [];
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
        $outcomes[] = trim($process->getOutput());
    }
    sort($outcomes);
    expect($outcomes)->toBe(['conflict', 'ok'])
        ->and($owner->table('calendar_settings')->where('company_id', $company->id)->value('version'))->toBe(2)
        ->and($owner->table('domain_events')->where('company_id', $company->id)->where('type', 'calendar.settings_changed')->count())->toBe(2);
});

it('dvě souběžné změny různých členů se vzájemně neodmítnou', function () {
    [$company] = Firmy::dve();
    $first = Firmy::user();
    $second = Firmy::user();
    Firmy::clen($company, $first);
    Firmy::clen($company, $second);
    $actor = Actor::system($company->id);
    app(Actions::class)->run($actor, new SetCalendarSettings([1 => [['08:00', '12:00']]], 30, null));
    foreach ([$first, $second] as $worker) {
        app(Actions::class)->run($actor, new SetMemberWorkingHours($worker->id, [1 => [['08:00', '10:00']]], null));
    }
    $owner = DB::connection(Connections::OWNER);
    $keys = [];
    foreach ([$first, $second] as $worker) {
        $membershipId = $owner->table('memberships')->where('company_id', $company->id)->where('user_id', $worker->id)->value('id');
        $keys[] = TransactionLock::key('calendar_member_working_hours', $company->id.':'.$membershipId);
    }
    foreach ($keys as $key) {
        $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$key]);
    }
    $processes = [];
    try {
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            Illuminate\Support\Facades\DB::statement("set application_name = 'calendar_members_test'");
            $result = app(App\Domain\Actions\Actions::class)->run(
                App\Domain\Actions\Actor::system($argv[1]),
                new App\Domain\Calendar\Actions\SetMemberWorkingHours($argv[2], [1 => [['09:00', '11:00']]], 1),
            );
            echo $result->outcome->value;
            PHP;
        foreach ([$first, $second] as $worker) {
            $process = new Process([PHP_BINARY, '-r', $script, $company->id, $worker->id], base_path(), [
                'APP_ENV' => 'testing', 'DB_DATABASE' => 'remeslobot_test', 'DB_URL' => '',
                'DB_OWNER_URL' => '', 'DB_RETENTION_URL' => '',
            ]);
            $process->start();
            $processes[] = $process;
        }
        $deadline = microtime(true) + 10;
        do {
            $owner->statement('select pg_stat_clear_snapshot()');
            $blocked = (int) $owner->scalar("select count(*) from pg_stat_activity where application_name = 'calendar_members_test' and wait_event_type = 'Lock'");
            if ($blocked === 2) {
                break;
            }
            foreach ($processes as $process) {
                if (! $process->isRunning()) {
                    throw new RuntimeException('Proces skončil před zámkem: '.$process->getOutput().$process->getErrorOutput());
                }
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        expect($blocked)->toBe(2);
    } finally {
        foreach ($keys as $key) {
            $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$key]);
        }
    }
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
            ->and(trim($process->getOutput()))->toBe('ok');
    }
    expect($owner->table('calendar_member_working_hours')->where('company_id', $company->id)->where('version', 2)->count())->toBe(2)
        ->and($owner->table('calendar_settings')->where('company_id', $company->id)->value('version'))->toBe(1);
});
