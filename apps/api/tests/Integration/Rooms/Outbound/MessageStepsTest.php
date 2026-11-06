<?php

use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StoredEvent;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Consumers\RecordMessageSteps;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanMessages;
use App\Domain\Steps\StepKind;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\PaidRecheck;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\Rooms;

/*
 * Zprávy parťáka v deníku (ADR 0033; rozhodnutí zakladatele 3. 11. 2026, bod 6: „zůstane stopa
 * v deníku“). Kroky zapisuje konzument logu nad `room.message_status_changed`, ne dispečer
 * po commitu: pád workeru mezi změnou stavu a krokem stopu neztratí. Konzument vidí jen
 * commitnuté události, proto bez obalující transakce.
 */

uses(CleanDatabase::class);

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

function recordMessageSteps(): void
{
    app(EventConsumers::class)->run();
}

it('zpráva držená tichými hodinami, zákazník mezitím napsal: v deníku zůstane „zahodil“ s důvodem, i když dispečer po stažení spadl', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 20:00');
    $customer = Outbound::customer($a, 'sms');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant));
    Outbound::at('2026-11-03 21:00');
    Rooms::sms($a, '+420731000111', 'Už jsem to vyřešil.');

    // Dispečer zprávu stáhne a „spadne“: kroky sám nepíše, další průchod zprávu jen přeskočí.
    Outbound::dispatch('2026-11-04 08:00');
    Outbound::dispatch('2026-11-04 08:01');
    $before = Outbound::steps($a);
    recordMessageSteps();
    recordMessageSteps();
    $steps = Outbound::steps($a);

    expect($before)->toBe([])
        ->and(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Withdrawn)
        ->and($steps)->toHaveCount(1)
        ->and($steps[0]->kind)->toBe(StepKind::Discarded)
        ->and($steps[0]->result)->toEqual([
            'message_id' => $message->id, 'room_id' => $customer['room'], 'initiated_by' => 'assistant',
            'status' => 'withdrawn', 'reason' => 'customer_wrote',
        ]);
});

it('přeověření z jiného modulu zprávu zastaví: v deníku je jeho důvod', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 20:00');
    $message = Outbound::initiated($a);
    PaidRecheck::$paid = [$message->id];

    Outbound::dispatch('2026-11-04 08:00');
    recordMessageSteps();

    expect(Outbound::steps($a)[0]->result['reason'] ?? null)->toBe('test_paid');
});

it('dohledání ukáže, že zpráva odešla: v deníku je „udělal“ jednou', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a, 'email');
    TestTransport::$send = 'timeout';
    Outbound::dispatch('2026-11-03 10:01');
    TestTransport::$lookup = 'sent';

    Outbound::dispatch('2026-11-03 10:02');
    recordMessageSteps();
    recordMessageSteps();
    $steps = Outbound::steps($a);

    expect($steps)->toHaveCount(1)
        ->and($steps[0]->kind)->toBe(StepKind::Did)
        ->and($steps[0]->result)->toEqual(['message_id' => $message->id, 'room_id' => $message->room_id, 'initiated_by' => 'assistant', 'status' => 'sent']);
});

it('táž událost zpracovaná znovu (konzument po pádu) krok nezdvojí: klíč kroku je odvozený ze zprávy a pokusu', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a);
    Outbound::dispatch('2026-11-03 10:01');
    $owner = DB::connection(Connections::OWNER);
    $events = array_map(
        fn (object $row) => StoredEvent::fromRow($row, app(EventTypes::class)),
        $owner->table('domain_events')->where('aggregate_id', $message->id)->where('type', 'room.message_status_changed')->orderBy('seq')->get()->all(),
    );

    foreach ([1, 2] as $ignored) {
        foreach ($events as $event) {
            CompanyContext::run($a->id, fn () => app(RecordMessageSteps::class)->handle($event));
        }
    }

    expect(array_map(fn ($step) => $step->kind, Outbound::steps($a)))->toBe([StepKind::Did]);
});

it('zprávu, kterou řemeslník napsal sám (#180), deník parťákovi nepřipíše; odpověď parťáka ano', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    $own = app(TradesmanMessages::class)->write(Outbound::tradesman($a), $customer['room'], 'Píšu sám.', null, 'test:own');
    $reply = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Reply));

    Outbound::dispatch('2026-11-03 10:02');
    recordMessageSteps();

    expect(Outbound::message($a, CompanyActions::string($own->data['message_id'] ?? null, 'Zpráva se nezařadila.'))->status)->toBe(OutboundStatus::Sent)
        ->and(array_map(fn ($step) => $step->result['message_id'] ?? null, Outbound::steps($a)))->toBe([$reply->id]);
});
