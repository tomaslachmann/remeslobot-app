<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WatcherThoughts;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;

/*
 * Oznámení řemeslníkovi o změně termínu myšlením (#231 část 3): konzument oznámení zmizel. Na podnět události termínu
 * Bára ve složce (`appointment_changes`) vidí, co se stalo a kdo to udělal, a řemeslníkovi to řekne (`notify_tradesman`).
 * Kód sám oznámení nezakládá (pojistku, když podnět stráž zahodí nebo sloučí, hlídá `SkippedChangeNoticeTest`). Šev 3
 * s fake modelem nad podnětem, který vznikl ze skutečné události a tah ho vzal.
 *
 * | Situace | Ve složce | Výsledek |
 * |---|---|---|
 * | zákazník přes odkaz zruší domluvený termín | řádek `appointment.cancelled` od `customer_link` s větou „Zákazník zrušil domluvený termín.“ | oznámení řemeslníkovi z tahu, zákazníkovi nic |
 * | řemeslník nepotvrdil podržení zákazníka do lhůty | řádek `appointment.released` od `system` s důvodem `expired` a větou o vypršelém podržení | oznámení řemeslníkovi z tahu |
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

/** Myslící tah nad místností zákazníka scény, který řemeslníkovi napíše `$text`; vrátí model. */
function noticeThought(Appointments $scene, string $text): FakeModel
{
    return WatcherThoughts::think($scene, Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => $text], id: 'call_notice'));
}

/** Podnět z poslední události typu `$type`: vznikl ze skutečné události, ne ručně (review #1344 L1). */
function noticeCue(Appointments $scene, string $type): AssistantCue
{
    return CompanyContext::run($scene->company->id, function () use ($type) {
        $event = app(EventLog::class)->find((int) DB::table('domain_events')->where('type', $type)->max('seq'));

        return AssistantCue::query()->where('source_ref', $event->id)->firstOrFail();
    });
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
    // Spouštěč podnětů začíná „teď“: první běh konzumentů ho postaví za domluvu, podnět vznikne jen ze zrušení.
    app(EventConsumers::class)->run();
    Appointments::ok($scene->cancel($scene->customer(), $id));
    app(EventConsumers::class)->run();

    $model = noticeThought($scene, 'Novák zrušil středeční termín v 9:00.');

    expect($scene->proposals('notice'))->toBe([])
        ->and($model->prompts()[0]->system)->toContain('"event":"appointment.cancelled","by":"customer_link","reason":"cancelled","what":"Zákazník zrušil domluvený termín."')
        ->and(noticeCue($scene, 'appointment.cancelled'))->status->toBe(CueStatus::Thought)->turn_id->not->toBeNull()
        ->and(thoughtNotices($scene))->toBe(['Novák zrušil středeční termín v 9:00.'])
        ->and(Outbound::outgoing($scene->company, WatcherThoughts::room($scene)))->toBe([]);
});

it('řemeslník nepotvrdil podržení zákazníka do lhůty: složka řekne, že se uvolnilo, a Bára mu to oznámí', function () {
    Outbound::at('2026-11-09 10:00');
    $scene = Appointments::scene();
    $id = $scene->held($scene->customer(), Appointments::slot('2026-11-12 09:00'));
    app(EventConsumers::class)->run();
    Turns::startAt(Outbound::at('2026-11-10 12:01'));
    Appointments::timers();
    app(EventConsumers::class)->run();

    $model = noticeThought($scene, 'Termín u Nováka ve čtvrtek v 9:00 jsi nepotvrdil, uvolnil se.');

    expect($scene->load($id)->state)->toBe(AppointmentState::Released)
        ->and($model->prompts()[0]->system)->toContain('"event":"appointment.released","by":"system","reason":"expired","what":"Podržený termín se uvolnil: lhůta na potvrzení vypršela."')
        ->and(noticeCue($scene, 'appointment.released'))->status->toBe(CueStatus::Thought)->turn_id->not->toBeNull()
        ->and(thoughtNotices($scene))->toBe(['Termín u Nováka ve čtvrtek v 9:00 jsi nepotvrdil, uvolnil se.'])
        ->and($scene->proposals('notice'))->toBe([]);
});
