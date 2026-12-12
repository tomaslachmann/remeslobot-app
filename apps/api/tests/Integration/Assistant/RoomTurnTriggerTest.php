<?php

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Events\EventConsumers;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Rooms\InboundQuarantine\ScreenInboundMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Quotes;
use Tests\Support\Rooms;
use Tests\Support\Rules;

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

it('dotaz z portálu (#274) pošle job tahu v režimu zákazník nad místností autora, kontaktní osoby nad její', function (bool $viaContact) {
    $a = Companies::create('Hájek podlahy');
    $customer = People::create($a, 'Jana Horáková', '+420777000111');
    $job = Jobs::create($a, $customer, 'Podlaha Horáková');
    $quote = CompanyActions::run($a, new CreateQuote($job, Quotes::content()))->data['quote_id'];
    expect(Quotes::run($a, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    $author = $customer;
    if ($viaContact) {
        $author = People::create($a, 'Petr Výbor', '+420777000222');
        Jobs::run($a, new AddJobContact($job, $author));
    }
    $token = app(PortalLinks::class)->issue(Rules::tradesman($a), $job, $author);
    Queue::fake();
    app(EventConsumers::class)->run();

    $this->post("/p/{$token}", ['step' => 'ask', 'subject' => $quote, 'key' => (string) Str::uuid7(), 'text' => 'Šlo by to jen v obýváku?'])->assertStatus(303);
    app(EventConsumers::class)->run();
    // Portál má karanténu: tah začne až po jejím jobu (#1758).
    Queue::assertNotPushed(RunAssistantTurn::class);
    app()->call([Queue::pushed(ScreenInboundMessage::class)->sole(), 'handle']);
    app(EventConsumers::class)->run();

    $room = CompanyContext::run($a->id, fn () => DB::table('rooms')->where('person_id', $author)->value('id'));
    Queue::assertPushedOn('assistant', RunAssistantTurn::class, fn (RunAssistantTurn $job) => [$job->companyId, $job->subjectType, $job->subjectId, $job->mode]
        === [$a->id, 'room', $room, AssistantMode::Customer]);
    Queue::assertPushed(RunAssistantTurn::class, 1);
})->with(['zákazník' => [false], 'kontaktní osoba' => [true]]);
