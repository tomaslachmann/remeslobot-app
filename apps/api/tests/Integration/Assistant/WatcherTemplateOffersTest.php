<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Confirmations\AppointmentConfirmedTemplate;
use App\Domain\Appointments\Confirmations\ConfirmationKey;
use App\Domain\Appointments\Templates\AppointmentMessageKey;
use App\Domain\Appointments\Waiting\StillConfirmingTemplate;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\AppointmentConfirmed\AppointmentConfirmedOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\StillConfirming\StillConfirmingOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\AppointmentsArea;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms\RecordingOutbound;
use Tests\Support\Rooms\WriteOutbound;

/*
 * Nabídky slibujících šablon v katalogu myšlení (#227 část 2b): „ozvu se do …“ (`still_confirming`) a potvrzený
 * termín (`appointment_confirmed`). Tvrzení ověří modul nabídky proti skutečnosti; oblast termínů je povolená, takže
 * brána volání pustí („proveď a oznam“) a rozhoduje jen nabídka. Šev 3 s fake modelem nad podnětem místnosti.
 *
 * | Nabídka | Termín | Výsledek |
 * |---|---|---|
 * | `still_confirming` | zákazník si ho podržel, čeká na řemeslníka, lhůta běží | zpráva s klíčem volání (bez ID termínu) |
 * | `still_confirming` | domluvený / nabídnutý řemeslníkem / cizího zákazníka / po lhůtě | `NOT_WAITING`, zákazníkovi nic |
 * | `appointment_confirmed` | domluvený, potvrzení ještě nemá | zpráva s klíčem s ID termínu (přeověření ji zastaví) |
 * | `appointment_confirmed` | jen podržený | `NOT_AGREED`, zákazníkovi nic |
 * | `appointment_confirmed` | potvrzení už má (od kódu, nebo z dřívějšího myšlení) | `ALREADY`, zákazníkovi nic |
 *
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake([RunAssistantTurn::class]);
    RecordingOutbound::reset();
    GrantedAreas::install(true, onlyType: AppointmentsArea::class);
});

function offerRoom(Appointments $scene): string
{
    return (string) CompanyContext::run($scene->company->id, fn () => RoomCustomer::roomIdOfPerson($scene->customerId));
}

/** Myslící tah nad místností zákazníka scény, který pošle šablonu `$template` k termínu `$appointment`; vrátí model. */
function offerTurn(Appointments $scene, string $template, string $appointment): FakeModel
{
    $company = $scene->company;
    $room = offerRoom($scene);
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    $model = FakeModel::swap([Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => $template, 'claims' => [['kind' => 'appointment', 'id' => $appointment]]], id: 'call_offer'), ReplyTurns::silent()]);
    Turns::run($company, $room, AssistantMode::Watcher);

    return $model;
}

/** Tah šablonu `$template` k termínu `$appointment` odmítne chybou `$refusal` a zákazníkovi nic nepřibude. */
function offerRefused(Appointments $scene, string $template, string $appointment, string $refusal): void
{
    $sentBefore = count(RecordingOutbound::$sent);
    $model = offerTurn($scene, $template, $appointment);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(sprintf($refusal, $appointment))
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(RecordingOutbound::$sent)->toHaveCount($sentBefore);
}

it('„ozvu se do …“ k termínu, který čeká na řemeslníka: zpráva odejde s klíčem volání bez ID termínu', function () {
    $scene = Appointments::scene();
    $appointment = $scene->held($scene->customer(), Appointments::slot('2026-11-11 09:00'));

    offerTurn($scene, StillConfirmingTemplate::NAME, $appointment);

    [$sent] = RecordingOutbound::$sent;
    expect(RecordingOutbound::$sent)->toHaveCount(1)
        ->and(RecordingOutbound::template($sent['message']))->toBe(StillConfirmingTemplate::NAME)
        ->and(AppointmentMessageKey::appointmentId($sent['key']))->toBeNull();
});

it('„ozvu se do …“ k termínu, který na řemeslníka nečeká: odmítnuto a zákazníkovi nic', function (string $case) {
    $scene = Appointments::scene();
    $slot = Appointments::slot('2026-11-11 09:00');
    $appointment = match ($case) {
        'domluvený' => $scene->agreed($slot),
        'nabídnutý řemeslníkem' => $scene->held($scene->tradesman(), $slot),
        'cizí zákazník' => ($other = $scene->otherCustomer())->held($other->customer(), $slot),
        'po lhůtě na potvrzení' => $scene->held($scene->customer(), $slot),
    };
    if ($case === 'cizí zákazník') {
        BlindFake::knows($appointment, 'test chyby: termín jiného zákazníka, který složka této místnosti nemá; fake ho posílá schválně');
    }
    if ($case === 'po lhůtě na potvrzení') {
        $this->travelTo($scene->load($appointment)->hold_expires_at?->addMinute());
    }

    offerRefused($scene, StillConfirmingTemplate::NAME, $appointment, StillConfirmingOffer::NOT_WAITING);
})->with(['domluvený', 'nabídnutý řemeslníkem', 'cizí zákazník', 'po lhůtě na potvrzení']);

it('potvrzení domluveného termínu: zpráva odejde s klíčem, který nese ID termínu', function () {
    $scene = Appointments::scene();
    $appointment = $scene->agreed(Appointments::slot('2026-11-11 09:00'));

    offerTurn($scene, AppointmentConfirmedTemplate::NAME, $appointment);

    [$sent] = RecordingOutbound::$sent;
    expect(RecordingOutbound::$sent)->toHaveCount(1)
        ->and(RecordingOutbound::template($sent['message']))->toBe(AppointmentConfirmedTemplate::NAME)
        ->and(Str::lower((string) AppointmentMessageKey::appointmentId($sent['key'])))->toBe(Str::lower($appointment));
});

it('potvrzení termínu, který jen čeká na řemeslníka: odmítnuto a zákazníkovi nic', function () {
    $scene = Appointments::scene();
    $appointment = $scene->held($scene->customer(), Appointments::slot('2026-11-11 09:00'));

    offerRefused($scene, AppointmentConfirmedTemplate::NAME, $appointment, AppointmentConfirmedOffer::NOT_AGREED);
});

it('potvrzení, které už zákazník k termínu má, myšlení znovu neposílá', function (bool $fromCode) {
    $scene = Appointments::scene();
    $appointment = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    if ($fromCode) {
        app(Actions::class)->run(Actor::assistant($scene->company->id), new WriteOutbound(offerRoom($scene), 'sms', 'Termín platí.', 'reply', idempotencyKey: ConfirmationKey::of($appointment), template: AppointmentConfirmedTemplate::NAME), 'test:confirmation:'.Str::uuid7());
    } else {
        offerTurn($scene, AppointmentConfirmedTemplate::NAME, $appointment);
        // Další den, ať nerozhodne pojistka „stejná šablona jednou za den“.
        $this->travelTo(Appointments::at('2026-11-10 10:00'));
    }

    offerRefused($scene, AppointmentConfirmedTemplate::NAME, $appointment, AppointmentConfirmedOffer::ALREADY);
})->with(['potvrzení od kódu' => true, 'potvrzení z dřívějšího myšlení' => false]);
