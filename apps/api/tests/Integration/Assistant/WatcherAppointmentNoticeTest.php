<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;

/*
 * Oznámení řemeslníkovi o změně termínu myšlením (#231 část 3): konzument oznámení zmizel. Na podnět události termínu
 * Bára ve složce (`appointment_changes`) vidí, co se stalo a kdo to udělal, a řemeslníkovi to řekne (`notify_tradesman`).
 * Kód sám oznámení nezakládá. Šev 3 s fake modelem nad podnětem.
 *
 * | Situace | Ve složce | Výsledek |
 * |---|---|---|
 * | zákazník přes odkaz zruší domluvený termín | řádek `appointment.cancelled` od `customer_link` s větou „Zákazník zrušil domluvený termín.“ | oznámení řemeslníkovi z tahu, zákazníkovi nic |
 * | řemeslník nepotvrdil podržení zákazníka do lhůty | řádek `appointment.released` od `system` s důvodem `expired`, bez věty o zákazníkovi | oznámení řemeslníkovi z tahu |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

function noticeRoom(Appointments $scene): string
{
    return (string) CompanyContext::run($scene->company->id, fn () => RoomCustomer::roomIdOfPerson($scene->customerId));
}

/** Myslící tah nad místností zákazníka scény, který řemeslníkovi napíše `$text`; vrátí model. */
function noticeThought(Appointments $scene, string $text): FakeModel
{
    $company = $scene->company;
    CompanyActions::run($company, new RecordCue('room', noticeRoom($scene), CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    $model = FakeModel::swap([Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => $text], id: 'call_notice'), ReplyTurns::silent()]);
    Turns::run($company, noticeRoom($scene), AssistantMode::Watcher);

    return $model;
}

/** @return list<string> texty oznámení řemeslníkovi z myšlení */
function thoughtNotices(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => Proposal::query()->whereNotNull('turn_id')->where('type', 'notice')->get()->map(fn (Proposal $notice) => $notice->payload['text'])->all());
}

it('zákazník přes odkaz zruší domluvený termín: Bára to ve složce vidí a řemeslníkovi to řekne', function () {
    Outbound::at('2026-11-09 10:00');
    $scene = Appointments::scene();
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    Appointments::ok($scene->cancel($scene->customer(), $id));
    app(EventConsumers::class)->run();

    $model = noticeThought($scene, 'Novák zrušil středeční termín v 9:00.');

    expect($scene->proposals('notice'))->toBe([])
        ->and($model->prompts()[0]->system)->toContain('"event":"appointment.cancelled","by":"customer_link","reason":"cancelled","what":"Zákazník zrušil domluvený termín."')
        ->and(thoughtNotices($scene))->toBe(['Novák zrušil středeční termín v 9:00.'])
        ->and(Outbound::outgoing($scene->company, noticeRoom($scene)))->toBe([]);
});

it('řemeslník nepotvrdil podržení zákazníka do lhůty: složka řekne, že se uvolnilo, a Bára mu to oznámí', function () {
    Outbound::at('2026-11-09 10:00');
    $scene = Appointments::scene();
    $id = $scene->held($scene->customer(), Appointments::slot('2026-11-12 09:00'));
    Outbound::at('2026-11-10 12:01');
    Appointments::timers();
    app(EventConsumers::class)->run();

    $model = noticeThought($scene, 'Termín u Nováka ve čtvrtek v 9:00 jsi nepotvrdil, uvolnil se.');

    expect($scene->load($id)->state)->toBe(AppointmentState::Released)
        ->and($model->prompts()[0]->system)->toContain('"event":"appointment.released","by":"system","reason":"expired"}')
        ->and(thoughtNotices($scene))->toBe(['Termín u Nováka ve čtvrtek v 9:00 jsi nepotvrdil, uvolnil se.'])
        ->and($scene->proposals('notice'))->toBe([]);
});
