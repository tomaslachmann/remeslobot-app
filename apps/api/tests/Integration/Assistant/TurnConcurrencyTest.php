<?php

use App\Domain\Events\EventConsumers;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\AppProcess;
use Tests\Support\Assistant\AssistantWorker;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\ModelCallRecords;
use Tests\Support\Rooms;

/*
 * Souběh tahů nad jednou místností (návrh §1.3, H4) ve skutečných procesech workeru nad
 * Postgresem: druhý job pro tutéž místnost neběží vedle prvního, počká a podnět se neztratí.
 */

uses(CleanDatabase::class);

it('dva joby jedné místnosti v souběžných workerech: druhý počká ve frontě, tah je jeden a vezme obě zprávy', function () {
    $a = Companies::create('Hájek instalatérství');
    config(['queue.default' => 'database']);
    app(EventConsumers::class)->run();
    $room = (string) Rooms::sms($a, '+420777123456', 'Kape mi baterie.')->roomId;
    Rooms::sms($a, '+420777123456', 'A ještě protéká kohoutek.');
    app(EventConsumers::class)->run();
    $queue = fn () => DB::connection(Connections::OWNER)->table('queue_jobs');
    $owner = DB::connection(Connections::OWNER);
    expect($queue()->count())->toBe(2);

    $owner->select('select pg_advisory_lock(?)', [AssistantWorker::MODEL_LOCK]);
    try {
        $first = AssistantWorker::start('turn-first', 'blocking');
        AppProcess::waitUntilBlocked('turn-first', 1, [$first]);

        // Druhý worker vezme druhý job, zámek místnosti nedostane a job vrátí do fronty.
        $second = AssistantWorker::run('turn-second', 'idle');
        expect($second->isSuccessful())->toBeTrue(AppProcess::output($second))
            ->and($queue()->count())->toBe(2)
            ->and($queue()->whereNull('reserved_at')->value('attempts'))->toBe(1)
            ->and(Turns::all($a))->toHaveCount(1);
    } finally {
        $owner->select('select pg_advisory_unlock(?)', [AssistantWorker::MODEL_LOCK]);
    }
    $first->wait();
    [$turn] = Turns::all($a);

    expect($first->isSuccessful())->toBeTrue(AppProcess::output($first))
        ->and($turn->state)->toBe('done')
        // Jedno volání tahu a jeho vynucená odpověď (#1070) nad týmiž vstupy.
        ->and(ModelCallRecords::questions(ModelCallRecords::all()))->toHaveCount(2)
        ->and(ModelCallRecords::questions(ModelCallRecords::all())[0])->toContain('Kape mi baterie.')->toContain('kohoutek')
        ->and($queue()->count())->toBe(1);

    // Vrácený job nečeká na odklad: na místnosti už nic nezodpovězeného není a nový tah nevznikne.
    $queue()->update(['available_at' => time()]);
    $last = AssistantWorker::run('turn-last', 'idle');

    expect($last->isSuccessful())->toBeTrue(AppProcess::output($last))
        ->and($queue()->count())->toBe(0)
        ->and(Turns::all($a))->toHaveCount(1)
        ->and(Turns::outbound($a, $room))->toHaveCount(1)
        ->and($owner->table('failed_jobs')->count())->toBe(0);
});
