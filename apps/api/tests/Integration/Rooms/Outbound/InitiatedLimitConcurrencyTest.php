<?php

use App\Domain\Rooms\InitiatedBy;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;

/*
 * Strop zahajovaných zpráv drží i v souběhu (#36): dvě převzetí zpráv téže místnosti ve dvou
 * procesech se pod zámkem místnosti spočítají za sebou, takže třetí odeslaná zpráva je jen
 * jedna. Bez zámku by odešly obě.
 */

uses(CleanDatabase::class);

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

it('dvě souběžná převzetí nad posledním místem ve stropu: odejde jedna zpráva, druhá se stáhne', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    foreach (range(1, 2) as $ignored) {
        Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant);
    }
    Outbound::dispatch('2026-11-03 10:01');
    $racing = array_map(fn () => Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant)), range(1, 2));

    $owner = DB::connection(Connections::OWNER);
    $key = TransactionLock::key('room', "{$a->id}:person:{$customer['person']}");
    $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$key]);
    $processes = [];
    try {
        $script = <<<'PHP'
            $now = Carbon\CarbonImmutable::parse('2026-11-03 10:05', 'Europe/Prague');
            Carbon\Carbon::setTestNow($now);
            Carbon\CarbonImmutable::setTestNow($now);
            Illuminate\Support\Facades\DB::statement("set application_name = 'outbound_limit_test'");
            app(App\Domain\Rooms\Outbound\Dispatch\Dispatcher::class)->dispatchQueued($argv[1], $argv[2]);
            PHP;
        foreach ($racing as $message) {
            $processes[] = AppProcess::start($script, [$a->id, $message->id]);
        }
        AppProcess::waitUntilBlocked('outbound_limit_test', 2, $processes);
    } finally {
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$key]);
    }
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));
    }
    $statuses = array_map(fn ($message) => Outbound::message($a, $message->id)->status?->value.':'.Outbound::message($a, $message->id)->status_reason, $racing);
    sort($statuses);

    expect($statuses)->toBe(['sent:', 'withdrawn:initiated_limit']);
});
