<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\EndReason;
use App\Domain\Appointments\Releases\ApologyNoSlotsTemplate;
use App\Domain\Appointments\Releases\ApologyTwoSlotsTemplate;
use App\Domain\Appointments\Templates\AppointmentMessageKey;
use App\Domain\Appointments\Waiting\StillConfirmingTemplate;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AlternativeSlots\AlternativeSlotsTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ApologyTwoSlots\ApologyTwoSlotsOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ReleasedAppointment;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\AppointmentsArea;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WatcherThoughts;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;

/*
 * Omluva po termínu, který nevyšel (#231 část 4): po `appointment.released(expired)` i `released(lost_collision)` se
 * Bára zamyslí a zákazníkovi pošle omluvu se dvěma jinými časy z kalendáře (`apology_two_slots`), nebo bez nich
 * (`apology_no_slots`, rozhodnutí orchestrátora čekající na potvrzení zakladatele). Obě jsou neutrální: odejdou bez
 * povolené oblasti. Šev 3 s fake modelem nad podnětem, skutečná fronta odchozích zpráv s hodinami databáze. „Teď“ je
 * pondělí 9. 11. 2026 10:00, lhůta na potvrzení úterý 10. 11. 12:00.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | Bára slíbila „ještě ověřuju“, řemeslník podržení do lhůty nepotvrdil | omluva se dvěma časy odejde; čas, který nevyšel, mezi nimi není; klíč nese uvolněný termín |
 * | podržení prohrálo srážku | omluva se dvěma časy odejde zákazníkovi, který srážku prohrál |
 * | dva jiné časy kalendář nemá | `apology_two_slots` odmítnuta (`NO_SLOTS`), `apology_no_slots` odejde |
 * | „mluvím jen já“ | zákazníkovi nic (`TemplateGuards::SILENT`), `alternative_slots` dá oba časy pro otázku řemeslníkovi |
 * | omluva k témuž termínu už odešla | druhá odmítnuta (`ALREADY`) |
 * | termín stáhl zákazník, termín je domluvený | odmítnuto (`NOT_RELEASED`) |
 * | `alternative_slots` nad termínem jiného zákazníka | chyba, žádné časy |
 *
 * TODO(#232): eval případy omluvy (vypršelé podržení po slibu, prohraná srážka, bez časů, „mluvím jen já“).
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    // Nic nepovoleno: omluvy jsou neutrální a odejdou i tak.
    GrantedAreas::install();
    // Zpráva zákazníka ze scény musí být před zprávami Báry, jinak se zahájená zpráva stáhne (`customer_wrote`).
    Outbound::at('2026-11-09 10:00');
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Volání šablony `$template` k termínu `$appointment` pro fake model. */
function apologyCall(string $template, string $appointment, string $id = 'call_apology'): Reply
{
    return Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => $template, 'claims' => [['kind' => 'appointment', 'id' => $appointment]]], id: $id);
}

/** Myslící tah nad místností zákazníka scény, který postupně udělá `$calls` a pak mlčí; vrátí model. */
function apologyThought(Appointments $scene, Reply ...$calls): FakeModel
{
    WatcherThoughts::cue($scene);
    $model = FakeModel::swap([...$calls, ReplyTurns::silent()]);
    Turns::run($scene->company, WatcherThoughts::room($scene), AssistantMode::Watcher);

    return $model;
}

/**
 * Omluvy v místnosti zákazníka scény.
 *
 * @return list<RoomMessage>
 */
function apologies(Appointments $scene): array
{
    return array_values(array_filter(Outbound::outgoing($scene->company, WatcherThoughts::room($scene)), fn (RoomMessage $message) => in_array($message->template, [ApologyTwoSlotsTemplate::NAME, ApologyNoSlotsTemplate::NAME], true)));
}

/** Zákazník si v pondělí podržel čtvrtek 12. 11. v 8:00 a řemeslník ho do lhůty (úterý 12:00) nepotvrdil. */
function expiredHold(Appointments $scene, ?Closure $whileWaiting = null): string
{
    $id = $scene->held($scene->customer(), Appointments::slot('2026-11-12 08:00'));
    if ($whileWaiting !== null) {
        $whileWaiting($id);
    }
    Outbound::at('2026-11-10 12:01');
    Appointments::timers();
    app(EventConsumers::class)->run();
    expect($scene->load($id))->state->toBe(AppointmentState::Released)->end_reason->toBe(EndReason::Expired);

    return $id;
}

it('po slibu „ještě ověřuju“ a vypršelém podržení Bára pošle omluvu se dvěma jinými časy', function () {
    GrantedAreas::install(granted: true, onlyType: AppointmentsArea::class);
    $scene = Appointments::scene();
    $id = expiredHold($scene, function (string $id) use ($scene): void {
        apologyThought($scene, apologyCall(StillConfirmingTemplate::NAME, $id, 'call_still'));
        Outbound::dispatch('2026-11-09 10:01');
    });

    apologyThought($scene, apologyCall(ApologyTwoSlotsTemplate::NAME, $id));
    $queued = apologies($scene);
    Outbound::dispatch('2026-11-10 12:02');

    // Čtvrtek v 8:00 je po uvolnění zase volný, ale nevyšel: místo něj pátek.
    expect($queued)->toHaveCount(1)
        ->and(Outbound::message($scene->company, $queued[0]->id))
        ->status->toBe(OutboundStatus::Sent)
        ->body->toEndWith('Omlouvám se, termín ve čtvrtek 12. listopadu v 8:00 nakonec nevyjde. Můžu vám nabídnout jiný čas: ve středu 11. listopadu ve 12:00, nebo v pátek 13. listopadu v 8:00. Napište mi, který se vám hodí.')
        ->and(Outbound::zulu($queued[0]->valid_until))->toBe('2026-11-11 11:00')
        ->and(AppointmentMessageKey::releasedOf((string) $queued[0]->idempotency_key))->toBe(Str::lower($id))
        ->and(array_map(fn (RoomMessage $message) => $message->template, Outbound::outgoing($scene->company, WatcherThoughts::room($scene))))->toBe([StillConfirmingTemplate::NAME, ApologyTwoSlotsTemplate::NAME]);
});

it('podržení prohrálo srážku: zákazník, který prohrál, dostane omluvu se dvěma jinými časy', function () {
    $novak = Appointments::scene();
    $dvorak = $novak->otherCustomer();
    $novak->held($novak->assistant(), Appointments::slot('2026-11-11 09:00'));
    $later = $dvorak->held($novak->assistant(), Appointments::slot('2026-11-11 09:00'));
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();
    Proposals::answer($novak->company, $novak->workerId, $novak->proposals('question')[0]->id, ['option' => 'accept']);
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();

    apologyThought($dvorak, apologyCall(ApologyTwoSlotsTemplate::NAME, $later));
    $queued = apologies($dvorak);
    Outbound::dispatch('2026-11-09 10:01');

    expect($dvorak->load($later)->end_reason)->toBe(EndReason::LostCollision)
        ->and($queued)->toHaveCount(1)
        ->and(Outbound::message($novak->company, $queued[0]->id))
        ->status->toBe(OutboundStatus::Sent)
        ->body->toEndWith('Omlouvám se, termín ve středu 11. listopadu v 9:00 nakonec nevyjde. Můžu vám nabídnout jiný čas: v úterý 10. listopadu ve 12:00, nebo ve středu 11. listopadu v 8:00. Napište mi, který se vám hodí.')
        ->and(apologies($novak))->toBe([]);
});

it('dva jiné časy kalendář nemá: omluva se dvěma časy neodejde, omluva bez časů ano', function () {
    $scene = Appointments::scene();
    $id = expiredHold($scene);
    $scene->calendarRow('absences', ['state' => 'active', 'during' => '[2026-11-10,2026-12-01)']);

    $model = apologyThought($scene, apologyCall(ApologyTwoSlotsTemplate::NAME, $id), apologyCall(ApologyNoSlotsTemplate::NAME, $id, 'call_no_slots'));
    $queued = apologies($scene);
    Outbound::dispatch('2026-11-10 12:02');

    expect(ReplyTurns::results($model)[0][0])->toContain(sprintf(ApologyTwoSlotsOffer::NO_SLOTS, $id))
        ->and($queued)->toHaveCount(1)
        ->and($queued[0]->template)->toBe(ApologyNoSlotsTemplate::NAME)
        ->and(Outbound::zulu($queued[0]->valid_until))->toBe('2026-11-12 07:00')
        ->and(Outbound::message($scene->company, $queued[0]->id))
        ->status->toBe(OutboundStatus::Sent)
        ->body->toEndWith('Omlouvám se, termín ve čtvrtek 12. listopadu v 8:00 nakonec nevyjde. Řemeslník se vám ozve s jiným časem.');
});

it('„mluvím jen já“: zákazníkovi omluva neodejde a Bára má oba jiné časy pro otázku řemeslníkovi', function () {
    $scene = Appointments::scene();
    $id = expiredHold($scene);
    Outbound::silent($scene->company, $scene->customerId);

    $model = apologyThought($scene, Reply::withToolCall(AlternativeSlotsTool::NAME, ['appointment' => $id], id: 'call_slots'), apologyCall(ApologyTwoSlotsTemplate::NAME, $id));
    [$slots, $refused] = ReplyTurns::results($model);

    expect($slots[1])->toBeFalse()
        ->and($slots[0])->toContain(json_encode(['source' => AlternativeSlotsTool::NAME, 'body' => ['appointment' => $id, 'slots' => [
            ['starts_at' => '2026-11-11T12:00:00+01:00', 'ends_at' => '2026-11-11T13:00:00+01:00'],
            ['starts_at' => '2026-11-13T08:00:00+01:00', 'ends_at' => '2026-11-13T09:00:00+01:00'],
        ]]], JSON_UNESCAPED_SLASHES))
        ->and($refused[0])->toStartWith(TemplateGuards::SILENT)
        ->and(apologies($scene))->toBe([]);
});

it('omluva k témuž termínu už odešla: druhá, ani bez časů, neodejde', function () {
    $scene = Appointments::scene();
    $id = expiredHold($scene);
    apologyThought($scene, apologyCall(ApologyTwoSlotsTemplate::NAME, $id));

    $model = apologyThought($scene, apologyCall(ApologyNoSlotsTemplate::NAME, $id));

    expect(ReplyTurns::results($model)[0][0])->toContain(sprintf(ReleasedAppointment::ALREADY, $id))
        ->and(array_map(fn (RoomMessage $message) => $message->template, apologies($scene)))->toBe([ApologyTwoSlotsTemplate::NAME]);
});

it('termín, který nevyšel kvůli zákazníkovi nebo pořád platí, omluvu nedostane', function (Closure $appointment, string $template) {
    $scene = Appointments::scene();
    $id = $appointment($scene);

    $model = apologyThought($scene, apologyCall($template, $id));

    expect(ReplyTurns::results($model)[0][0])->toContain(sprintf(ReleasedAppointment::NOT_RELEASED, $id))
        ->and(apologies($scene))->toBe([]);
})->with([
    'zákazník žádost stáhl' => [function (Appointments $scene): string {
        $id = $scene->held($scene->customer(), Appointments::slot('2026-11-12 08:00'));
        Appointments::ok($scene->cancel($scene->customer(), $id));
        expect($scene->load($id)->end_reason)->toBe(EndReason::Withdrawn);

        return $id;
    }, ApologyTwoSlotsTemplate::NAME],
    'termín je domluvený' => [fn (Appointments $scene): string => $scene->agreed(Appointments::slot('2026-11-12 08:00')), ApologyNoSlotsTemplate::NAME],
]);

it('alternative_slots nad termínem jiného zákazníka žádné časy nedá', function () {
    $novak = Appointments::scene();
    $dvorak = $novak->otherCustomer();
    $foreign = $dvorak->held($dvorak->customer(), Appointments::slot('2026-11-12 08:00'));

    $model = apologyThought($novak, Reply::withToolCall(AlternativeSlotsTool::NAME, ['appointment' => $foreign], id: 'call_slots'));

    expect(ReplyTurns::results($model)[0][0])->toContain(sprintf(AlternativeSlotsTool::NOT_FOUND, $foreign));
});
