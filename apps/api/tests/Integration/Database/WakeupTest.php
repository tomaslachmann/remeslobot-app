<?php

use App\Domain\Events\EventLog;
use App\Support\Database\Wakeup;
use App\Support\Queue\QueueWorkers;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\AppProcess;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;
use Tests\Support\Queue\ShortJob;
use Tests\Support\Rooms;

uses(CistaDatabaze::class);

beforeEach(function () {
    config(['queue.default' => 'database']);
});

/** Jak dlouho čekání trvalo (sekundy) a jestli proces probudilo upozornění. */
function timedWait(string $channel, float $seconds): array
{
    $started = hrtime(true);
    $woken = Wakeup::wait($channel, $seconds);

    return [$woken, (hrtime(true) - $started) / 1e9];
}

it('commit jobu probudí worker jeho fronty hned, ne až po pojistce', function () {
    $channel = app(QueueWorkers::class)->channel('assistant');
    // První čekání začne poslouchat a bez upozornění doběhne do pojistky.
    expect(timedWait($channel, 0.2))->sequence(
        fn ($woken) => $woken->toBeFalse(),
        fn ($took) => $took->toBeGreaterThanOrEqual(0.19),
    );
    dispatch((new ShortJob)->onQueue('assistant'));

    expect(timedWait($channel, 5))->sequence(
        fn ($woken) => $woken->toBeTrue('Zařazení jobu worker neprobudilo.'),
        fn ($took) => $took->toBeLessThan(0.5),
    );
    // Upozornění se vybrala všechna: další čekání doběhne do pojistky.
    expect(timedWait($channel, 0.3))->sequence(
        fn ($woken) => $woken->toBeFalse(),
        fn ($took) => $took->toBeGreaterThanOrEqual(0.29),
    );
});

it('upozornění z více commitů proces probudí jednou, další čekání doběhne do pojistky', function () {
    $channel = app(QueueWorkers::class)->channel('assistant');
    Wakeup::wait($channel, 0.1);
    // Dvě transakce, dvě upozornění; vlastní spojení je dostane ještě před koncem commitu.
    DB::transaction(fn () => dispatch((new ShortJob)->onQueue('assistant')));
    DB::transaction(fn () => dispatch((new ShortJob)->onQueue('assistant')));

    expect(timedWait($channel, 5))->sequence(
        fn ($woken) => $woken->toBeTrue('Zařazení jobů worker neprobudilo.'),
        fn ($took) => $took->toBeLessThan(0.5),
    );
    expect(timedWait($channel, 0.3))->sequence(
        fn ($woken) => $woken->toBeFalse('Nahromaděné upozornění probudilo worker podruhé.'),
        fn ($took) => $took->toBeGreaterThanOrEqual(0.29),
    );
});

it('upozornění jiného kanálu, který spojení také poslouchá, čekání neukončí', function () {
    $workers = app(QueueWorkers::class);
    Wakeup::wait($workers->channel('default'), 0.1);
    Wakeup::wait($workers->channel('assistant'), 0.1);

    dispatch((new ShortJob)->onQueue('default'));

    expect(timedWait($workers->channel('assistant'), 0.3))->sequence(
        fn ($woken) => $woken->toBeFalse('Upozornění fronty default probudilo čekání fronty assistant.'),
        fn ($took) => $took->toBeGreaterThanOrEqual(0.29),
    );

    // Vlastní upozornění zařazené za cizím se neztratí; cizí se s probuzením vybere také.
    dispatch((new ShortJob)->onQueue('default'));
    dispatch((new ShortJob)->onQueue('assistant'));

    expect(timedWait($workers->channel('assistant'), 3))->sequence(
        fn ($woken) => $woken->toBeTrue('Upozornění fronty assistant za upozorněním fronty default se ztratilo.'),
        fn ($took) => $took->toBeLessThan(0.5),
    );
    expect(timedWait($workers->channel('default'), 0.3))->sequence(
        fn ($woken) => $woken->toBeFalse('Upozornění fronty default zůstalo ve frontě spojení.'),
        fn ($took) => $took->toBeGreaterThanOrEqual(0.29),
    );
});

it('proud upozornění jiného kanálu lhůtu čekání neposune', function () {
    $workers = app(QueueWorkers::class);
    $default = $workers->channel('default');
    // Druhý proces posílá 10 s každých 50 ms upozornění fronty default; `stop(0)` ho ukončí hned.
    $notifier = AppProcess::start(<<<'SCRIPT'
        $until = hrtime(true) + 10_000_000_000;
        while (hrtime(true) < $until) {
            Illuminate\Support\Facades\DB::select('select pg_notify(?, ?)', [$argv[1], '']);
            usleep(50_000);
        }
        SCRIPT, [$default]);
    // Proud běží, až ho proces sám uslyší (tím zároveň poslouchá kanál default).
    expect(Wakeup::wait($default, 10))->toBeTrue('Proud upozornění nezačal. '.$notifier->getErrorOutput());

    expect(timedWait($workers->channel('assistant'), 0.5))->sequence(
        fn ($woken) => $woken->toBeFalse(),
        fn ($took) => $took->toBeGreaterThanOrEqual(0.49)->toBeLessThan(3),
    )->and($notifier->isRunning())->toBeTrue('Proud skončil dřív než čekání: test nic neověřil.');
    $notifier->stop(0);
});

it('spojení ukončené během čekání čekání ukončí bez chyby', function () {
    $channel = app(QueueWorkers::class)->channel('default');
    Wakeup::wait($channel, 0.1);
    $pid = DB::scalar('select pg_backend_pid()');
    // Druhý proces ukončí spojení testu, až čeká: spojení je nečinné po kontrole
    // `pg_listening_channels`, posledním dotazu `Wakeup::wait` před `getNotify`. Dřívější ukončení
    // by Laravel tiše obnovil a test by spadl se zavádějící zprávou. Čekání na stav má mez 10 s.
    $killer = AppProcess::start(<<<'SCRIPT'
        $owner = Illuminate\Support\Facades\DB::connection(App\Support\Tenancy\Connections::OWNER);
        Tests\Support\AppProcess::waitUntil(fn () => $owner->scalar(
            "select exists(select from pg_stat_activity where pid = ? and state = 'idle' and query like '%pg_listening_channels%')",
            [(int) $argv[1]],
        ), [], 'Spojení testu nezačalo čekat na upozornění');
        $owner->select('select pg_terminate_backend(?)', [(int) $argv[1]]);
        SCRIPT, [(string) $pid]);

    // Nezachycenou chybu vypíše PHP v příkazové řádce na standardní výstup, proto oba výstupy.
    $killerOutput = fn () => $killer->getOutput().$killer->getErrorOutput();

    expect(timedWait($channel, 15))->sequence(
        fn ($woken) => $woken->toBeFalse(),
        fn ($took) => $took->toBeLessThan(10, 'Ukončené spojení čekání neukončilo. '.$killerOutput()),
    );
    $killer->wait();
    expect($killer->isSuccessful())->toBeTrue($killerOutput())
        ->and(DB::scalar('select pg_backend_pid()'))->not->toBe($pid);
});

it('job jiné fronty ani zrušená transakce worker nebudí', function () {
    $channel = app(QueueWorkers::class)->channel('assistant');
    Wakeup::wait($channel, 0.1);

    dispatch((new ShortJob)->onQueue('default'));
    DB::beginTransaction();
    dispatch((new ShortJob)->onQueue('assistant'));
    DB::rollBack();

    expect(Wakeup::wait($channel, 0.3))->toBeFalse();
});

it('zapsaná událost probudí konzumenty logu', function () {
    Wakeup::wait(EventLog::CHANNEL, 0.1);
    Rooms::sms(Firmy::vytvor('Hájek instalatérství'), '+420777123456', 'Kape mi baterie.');

    expect(timedWait(EventLog::CHANNEL, 5))->sequence(
        fn ($woken) => $woken->toBeTrue('Zápis události konzumenty neprobudil.'),
        fn ($took) => $took->toBeLessThan(0.5),
    );
});

it('po ztrátě spojení začne proces poslouchat na novém a probuzení zase funguje', function () {
    $channel = app(QueueWorkers::class)->channel('default');
    Wakeup::wait($channel, 0.1);
    $before = DB::scalar('select pg_backend_pid()');
    DB::connection(Connections::OWNER)->select('select pg_terminate_backend(?)', [$before]);

    // Upozornění na mrtvém spojení přijít nemůže: čekání doběhne do pojistky na novém spojení.
    expect(Wakeup::wait($channel, 0.2))->toBeFalse()
        ->and(DB::scalar('select pg_backend_pid()'))->not->toBe($before);
    dispatch((new ShortJob)->onQueue('default'));

    expect(timedWait($channel, 5))->sequence(
        fn ($woken) => $woken->toBeTrue('Po novém připojení probuzení nefunguje.'),
        fn ($took) => $took->toBeLessThan(0.5),
    );
});

it('uvnitř transakce na probuzení čekat nejde', function () {
    DB::transaction(fn () => Wakeup::wait(EventLog::CHANNEL, 1));
})->throws(LogicException::class, 'mimo transakci');
