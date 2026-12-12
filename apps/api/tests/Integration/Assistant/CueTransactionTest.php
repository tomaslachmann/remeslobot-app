<?php

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueTrigger;
use App\Domain\Assistant\RecoverAssistantTurn;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\WatcherJobsDeferred;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Rooms;

/*
 * Tabulky testů #222 a #500, první řádek: job `watcher` jde do fronty ve stejné transakci jako podnět.
 * Skutečná fronta `database` (`queue_jobs`), bez fake: pád konzumenta musí odnést obojí. Poslední test
 * hlídá, že na `sync` job watcher spolkne testová roura ({@see WatcherJobsDeferred}).
 */

uses(CleanDatabase::class);

it('pád konzumenta odnese podnět i job watcher, opakování je založí znovu', function () {
    config(['queue.default' => 'database']);
    $a = Companies::create('Hájek podlahy');
    $first = Rooms::sms($a, '+420777123456', 'Kape mi baterie.');
    Outbound::silent($a, (string) $first->senderPersonId);
    app(EventConsumers::class)->run();
    Rooms::sms($a, '+420777123456', 'A ještě ten kohoutek.');
    $event = CompanyContext::run($a->id, fn () => app(EventLog::class)->find((int) DB::table('domain_events')->where('type', 'room.message_screened')->max('seq')));
    $thinkingJobs = fn () => DB::table('queue_jobs')->where('payload', 'like', '%AssistantMode:Watcher%')->count();
    $cues = fn () => CompanyContext::run($a->id, fn () => AssistantCue::query()->count());
    $inside = [];

    try {
        CompanyContext::run($a->id, function () use ($event, $thinkingJobs, &$inside) {
            DB::transaction(function () use ($event, $thinkingJobs, &$inside) {
                app(CueTrigger::class)->handle($event);
                $inside = [AssistantCue::query()->count(), $thinkingJobs()];

                throw new RuntimeException('Pád konzumenta před posunem kurzoru.');
            });
        });
    } catch (RuntimeException) {
    }

    expect($inside)->toBe([1, 1])
        ->and($cues())->toBe(0)
        ->and($thinkingJobs())->toBe(0);

    app(EventConsumers::class)->run();

    expect($cues())->toBe(1)->and($thinkingJobs())->toBe(1);
});

it('pád konzumenta u události termínu odnese podnět i job watcher', function () {
    config(['queue.default' => 'database']);
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $novak = Appointments::scene();
    app(EventConsumers::class)->run();
    $novak->agreed(Appointments::slot('2026-11-11 09:00'));
    $event = CompanyContext::run($novak->company->id, fn () => app(EventLog::class)->find((int) DB::table('domain_events')->where('type', 'appointment.agreed')->max('seq')));
    $thinkingJobs = fn () => DB::table('queue_jobs')->where('payload', 'like', '%AssistantMode:Watcher%')->count();
    $inside = [];

    try {
        CompanyContext::run($novak->company->id, function () use ($event, $thinkingJobs, &$inside) {
            DB::transaction(function () use ($event, $thinkingJobs, &$inside) {
                app(CueTrigger::class)->handle($event);
                $inside = [AssistantCue::query()->where('source_ref', $event->id)->count(), $thinkingJobs()];

                throw new RuntimeException('Pád konzumenta před posunem kurzoru.');
            });
        });
    } catch (RuntimeException) {
    }

    expect($inside)->toBe([1, 1])
        ->and(CompanyContext::run($novak->company->id, fn () => AssistantCue::query()->where('source_ref', $event->id)->count()))->toBe(0)
        ->and($thinkingJobs())->toBe(0);
});

it('podnět na frontě sync: job watcher se v testech jen zapíše, tah neběží uvnitř akce, která ho poslala', function () {
    $a = Companies::create('Hájek podlahy');
    $first = Rooms::sms($a, '+420777123456', 'Kape mi baterie.');
    Outbound::silent($a, (string) $first->senderPersonId);
    app(EventConsumers::class)->run();
    Rooms::sms($a, '+420777123456', 'A ještě ten kohoutek.');

    app(EventConsumers::class)->run();

    expect(array_map(fn (RunAssistantTurn|RecoverAssistantTurn $job) => [$job::class, $job->mode, $job->subjectId], WatcherJobsDeferred::$deferred))
        ->toBe([[RunAssistantTurn::class, AssistantMode::Watcher, (string) $first->roomId]])
        ->and(CompanyContext::run($a->id, fn () => DB::table('assistant_turns')->where('mode', 'watcher')->count()))->toBe(0);
});
