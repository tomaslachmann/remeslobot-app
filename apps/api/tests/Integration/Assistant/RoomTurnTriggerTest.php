<?php

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Events\EventConsumers;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Rooms;

/*
 * Příchozí zpráva místnosti spustí tah: konzument logu po commitu pošle job tahu nad místností
 * v režimu, který kanál obsluhuje. Konzument vidí jen commitnuté události, proto čistá databáze.
 */

uses(CleanDatabase::class);

it('zpráva zákazníka SMS pošle job tahu v režimu zákazník nad její místností, do fronty assistant', function () {
    $a = Companies::create('Hájek instalatérství');
    Queue::fake();
    // Konzument začíná od teď: první běh založí kurzor.
    app(EventConsumers::class)->run();
    $room = Rooms::sms($a, '+420777123456', 'Kape mi baterie.')->roomId;

    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();

    Queue::assertPushedOn('assistant', RunAssistantTurn::class, fn (RunAssistantTurn $job) => [$job->companyId, $job->subjectType, $job->subjectId, $job->mode]
        === [$a->id, 'room', $room, AssistantMode::Customer]);
    Queue::assertPushed(RunAssistantTurn::class, 1);
});

it('zpráva z hovoru tah nespustí: telefon běží synchronně (#45) a žádný režim jeho kanál nebere', function () {
    $a = Companies::create('Hájek instalatérství');
    Queue::fake();
    app(EventConsumers::class)->run();
    Rooms::hiddenCall($a, 'call-1');

    app(EventConsumers::class)->run();

    Queue::assertNotPushed(RunAssistantTurn::class);
});
