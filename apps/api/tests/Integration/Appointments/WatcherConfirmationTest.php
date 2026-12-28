<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Appointments\Confirmations\AppointmentConfirmedTemplate;
use App\Domain\Appointments\DayBefore\TomorrowConfirmTemplate;
use App\Domain\Appointments\Templates\AppointmentMessageKey;
use App\Domain\Appointments\Templates\AppointmentTime;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Potvrzení termínu z myšlení proti potvrzení od kódu po souhlasu řemeslníka (#1615, review #1969): zákazník dostane
 * potvrzení jednou, ať přijde první kterékoli, a když se to z myšlení nedoručí, řemeslník se to dozví. Bára čas podrží,
 * řemeslník ho potvrdí a myšlení pošle potvrzení dřív, než doběhne konzument. Model je fake, zbytek je skutečný.
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 */
uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    Outbound::at('2026-11-09 10:00');
    GrantedAreas::install(false);
    app(EventConsumers::class)->run();
});

afterEach(fn () => Outbound::resetClock());

/** Bára podrží čtvrtek 11:00 a řemeslník ho potvrdí; konzumenti po potvrzení ještě neběželi. Vrátí ID termínu. */
function agreedBeforeConsumer(Appointments $scene): string
{
    FakeModel::swap([HoldTurns::call(HoldTurns::input(Appointments::slot('2026-11-12 11:00'), $scene->jobId)), ReplyTurns::call('Ověřím to s řemeslníkem a ozvu se vám.'), ReplyTurns::checkPasses()]);
    Turns::run($scene->company, HoldTurns::room($scene));
    HoldTurns::consumers();
    $id = HoldTurns::appointments($scene)[0]->id;
    Appointments::ok($scene->confirm($scene->tradesman(), $id));

    return $id;
}

/** Myšlení pošle do místnosti `$room` šablonu `$name` (výchozí potvrzení) k termínu `$id` (klíč zprávy z myšlení); vrátí zprávu. */
function watcherConfirmation(Appointments $scene, string $id, string $room, string $name = AppointmentConfirmedTemplate::NAME): RoomMessage
{
    $key = AppointmentMessageKey::of('watcher:call_offer', $id);

    return CompanyContext::run($scene->company->id, function () use ($scene, $id, $room, $key, $name) {
        $template = app(MessageTemplates::class)->render($name, AppointmentTime::in(Company::current()->timezone, $scene->load($id)->startsAt()));
        Appointments::ok(app(CustomerOutbox::class)->send(Actor::assistant($scene->company->id), $room, $template, InitiatedBy::Assistant, null, $key));

        return RoomMessage::query()->where('idempotency_key', $key)->firstOrFail();
    });
}

/** @return list<string> klíče všech potvrzení termínu ve firmě */
function confirmationKeys(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => RoomMessage::query()->where('template', AppointmentConfirmedTemplate::NAME)->orderBy('created_at')->pluck('idempotency_key')->all());
}

/** @return list<string> zprávy řemeslníkovi, že se potvrzení nedoručilo */
function undeliveredToTradesman(Appointments $scene): array
{
    return array_values(array_filter(array_map(fn (Proposal $notice) => $notice->payload['text'], $scene->proposals('notice')), fn (string $text) => str_contains($text, 'ještě neví')));
}

it('potvrzení z myšlení v jakémkoli stavu konzument nezdvojí: čekající, vrácené, stažené i nedoručené', function (OutboundStatus $status) {
    $scene = Appointments::scene();
    $id = agreedBeforeConsumer($scene);
    $message = watcherConfirmation($scene, $id, HoldTurns::room($scene));
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $message->id)->update(['status' => $status->value]);

    HoldTurns::consumers();

    expect(confirmationKeys($scene))->toBe([$message->idempotency_key]);
})->with([
    've frontě' => OutboundStatus::Queued,
    'vrácené řemeslníkem' => OutboundStatus::Undone,
    'stažené' => OutboundStatus::Withdrawn,
    'nedoručené' => OutboundStatus::Failed,
]);

it('potvrzení z myšlení ve spojené místnosti konzument nezdvojí', function () {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    $id = agreedBeforeConsumer($scene);
    $message = watcherConfirmation($scene, $id, $room);
    // Potvrzení zůstalo v místnosti, která se pak spojila s místností zákazníka.
    $merged = Rooms::receive($scene->company, new IncomingMessage('sms', 'test', 'merged', 'Jen se ptám.', conversationKey: 'merged'))->roomId;
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $message->id)->update(['room_id' => $merged]);
    DB::connection(Connections::OWNER)->table('rooms')->where('id', $merged)->update(['assigned_room_id' => $room]);

    HoldTurns::consumers();

    expect(confirmationKeys($scene))->toBe([$message->idempotency_key]);
});

it('nedoručené potvrzení z myšlení řemeslník pozná: neskončí tichem (review #1969 S2)', function (Closure $breakDelivery, string $status) {
    $scene = Appointments::scene();
    $id = agreedBeforeConsumer($scene);
    $message = watcherConfirmation($scene, $id, HoldTurns::room($scene));
    HoldTurns::consumers();
    expect(undeliveredToTradesman($scene))->toBe([]);

    $breakDelivery($scene);
    Outbound::dispatch('2026-11-09 10:02');
    HoldTurns::consumers();

    expect(Rooms::message($scene->company, $message->id)->status->value)->toBe($status)
        ->and(confirmationKeys($scene))->toBe([$message->idempotency_key])
        ->and(undeliveredToTradesman($scene))->toHaveCount(1)
        ->and(app(EventConsumers::class)->blocked())->toBe([]);
})->with([
    'zákazník nemá kam psát' => [fn (Appointments $scene) => People::unreachable($scene->customerId), 'failed'],
    'zahajování vypnuté ve frontě' => [fn (Appointments $scene) => Outbound::window($scene->company, [1 => [], 2 => [], 3 => [], 4 => [], 5 => [], 6 => [], 7 => []], $scene->tradesman()), 'withdrawn'],
]);

it('nedoručená jiná šablona z myšlení k termínu se jako nedoručené potvrzení neoznamuje', function () {
    $scene = Appointments::scene();
    // Termín domluvený bez Bářina podržení: potvrzení od kódu nevznikne, nedoručit se může jen šablona z myšlení.
    $id = $scene->agreed(Appointments::slot('2026-11-12 11:00'));
    HoldTurns::consumers();
    $message = watcherConfirmation($scene, $id, HoldTurns::room($scene), TomorrowConfirmTemplate::NAME);
    People::unreachable($scene->customerId);

    Outbound::dispatch('2026-11-09 10:02');
    HoldTurns::consumers();

    expect(Rooms::message($scene->company, $message->id)->status)->toBe(OutboundStatus::Failed)
        ->and(undeliveredToTradesman($scene))->toBe([]);
});
