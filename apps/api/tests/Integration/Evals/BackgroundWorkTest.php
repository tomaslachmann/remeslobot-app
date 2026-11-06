<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Evals\Kinds\Turn\Background\BackgroundWork;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Evals\Kinds\Turn\World\TurnWorlds;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Events\RecordingConsumer;
use Tests\Support\Events\RecordTestEvent;
use Tests\Support\Events\RecordTestEvents;
use Tests\Support\Events\TestEvents;

/*
 * Práce na pozadí po tazích evalu nad eval databází, ve které zůstávají data starších běhů:
 * nahromaděný log i bloky jiných firem nesmí běh shodit ani skrýt selhání nad firmou běhu.
 * Jen testovací konzument, ať test nepouští všechny konzumenty aplikace.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TestEvents::register();
    $this->consumers = new EventConsumers([new RecordingConsumer], app(EventLog::class));
    app()->instance(EventConsumers::class, $this->consumers);
    config(['ai.evals.database' => DB::scalar('select current_database()')]);
    $this->world = app(TurnWorlds::class)->create('Hájek instalatérství');
});

function recordInRun(TurnWorld $world, RecordTestEvent|RecordTestEvents $action): void
{
    expect(app(Actions::class)->run(Actor::system($world->companyId), $action)->ok())->toBeTrue();
}

it('dožene nahromaděný log přes víc než deset dávek na konzumenta bez falešné chyby zacyklení', function () {
    // Konzument od začátku logu (třeba nový po aktualizaci): 1 050 událostí, dávka je 100.
    recordInRun($this->world, new RecordTestEvents(1050));

    app(BackgroundWork::class)->settle($this->world);

    expect(count(array_filter(RecordingConsumer::$processed, fn (array $event) => $event['test'])))->toBe(1050)
        ->and($this->consumers->run())->toBe(0);
});

it('selhání konzumenta nad událostí firmy běhu najde i za stovkou bloků jiných firem', function () {
    $other = Companies::create('Novák instalace');
    $this->consumers->run();
    expect(app(Actions::class)->run(Actor::system($other->id), new RecordTestEvent(1))->ok())->toBeTrue();
    $owner = DB::connection(Connections::OWNER);
    $seq = $owner->scalar('select max(seq) from domain_events where company_id = ?', [$other->id]);
    // Bloky starých běhů zůstávají v eval databázi navždy; v provozním seznamu jsou před blokem běhu.
    $owner->insert("insert into event_consumers (name) select 'test.old-' || g from generate_series(1, 101) g");
    $owner->insert(<<<'SQL'
        insert into event_consumer_blocks (id, company_id, consumer, last_seq, failed_seq, failures, retry_at, status, created_at, updated_at)
        select gen_random_uuid(), ?, 'test.old-' || g, 0, ?, 3, '2000-01-01', 'stopped', now(), now() from generate_series(1, 101) g
        SQL, [$other->id, $seq]);
    Exceptions::fake();
    RecordingConsumer::$failOn = 7;
    recordInRun($this->world, new RecordTestEvent(7));

    expect(fn () => app(BackgroundWork::class)->settle($this->world))
        ->toThrow(RuntimeException::class, 'Konzument test.recording selhal nad událostí firmy běhu')
        // Prvních sto bloků provozního seznamu je jen jiné firmy.
        ->and(array_unique(array_column($this->consumers->blocked(), 'company_id')))->toBe([$other->id]);
});

it('bloky jiných firem běh neshodí', function () {
    $other = Companies::create('Novák instalace');
    $this->consumers->run();
    Exceptions::fake();
    RecordingConsumer::$failOn = 7;
    expect(app(Actions::class)->run(Actor::system($other->id), new RecordTestEvent(7))->ok())->toBeTrue();
    recordInRun($this->world, new RecordTestEvent(8));

    app(BackgroundWork::class)->settle($this->world);

    expect(array_column($this->consumers->blocked(), 'company_id'))->toBe([$other->id])
        ->and($this->world->read(fn () => $this->consumers->blockedInCurrentCompany()))->toBe([]);
});
