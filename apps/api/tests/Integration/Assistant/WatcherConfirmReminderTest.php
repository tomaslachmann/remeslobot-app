<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Rechecks\StillAwaiting\StillAwaitingRecheck;
use App\Domain\Appointments\Reminders\ReminderTemplate;
use App\Domain\Appointments\Side;
use App\Domain\Appointments\Templates\AppointmentMessageKey;
use App\Domain\Appointments\Waiting\StillConfirmingTemplate;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ConfirmReminder\ConfirmReminderOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Calendar\Actions\SetCalendarSettings;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\AppointmentsArea;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WatcherThoughts;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;

/*
 * Připomínka nepotvrzeného termínu myšlením (#231 část 1b): konzument připomínek zmizel, na `appointment.hold_expiring`
 * se Bára zamyslí a připomínku pošle šablonou `confirm_reminder` podle samostatnosti oblasti termínů. Zpráva k termínu,
 * který na někoho čeká, se před odesláním přeověří (`StillAwaitingRecheck`). Šev 3 s fake modelem nad podnětem,
 * skutečná fronta odchozích zpráv s hodinami databáze.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | firma pracuje v sobotu, lhůta v sobotu, povolená jen oblast termínů | připomínka odejde v sobotu v okně o víkendu, platí do lhůty, klíč nese termín, stranu a verzi |
 * | oblast termínů nepovolená | karta pro řemeslníka, zákazníkovi nic neodešlo |
 * | řemeslník kartu schválí, termín se nezmění | připomínka odejde; klíč nese verzi termínu i po schválení |
 * | připomínka čeká na ráno, zákazník mezitím termín potvrdí | stažená (`appointment_not_awaiting`) |
 * | „pořád ověřuju“ čeká na ráno, řemeslník mezitím termín potvrdí | stažená (`appointment_not_awaiting`) |
 * | připomínka čeká na ráno, řemeslník změní čas nabídky, zákazník navrhne jiný, kolo tam a zpět, řemeslník nabídku uvolní | stažená (review #1330 S1, L2) |
 * | „pořád ověřuju“ čeká na ráno, zákazník mezitím navrhne jiný čas | stažená (review #1330 S1) |
 * | zpráva k termínu bez strany v klíči | přeověření čekajícího termínu ji nechá být |
 * | obnovený tah nad termínem, který se mezitím změnil, zavolá šablonu znovu | jiný klíč, ale druhá zpráva nevznikne (`ALREADY_SENT`, jedna zpráva na tah; jinak `TemplateGuards`); stará se stáhne |
 * | připomínka k termínu, který čeká na řemeslníka, nebo po uplynulé lhůtě | odmítnuto (`NOT_AWAITING`), nic neodešlo |
 * | řemeslník zvolí „Ještě počkat“ (lhůta středa 12:00), první připomínka odešla den předem | nová připomínka odejde, platí do nové lhůty, klíč nese novou verzi; opakované volání druhou nepřidá |
 * | první připomínka se po lhůtě stáhla neodeslaná (`past_valid_until`), i týž den | po „Ještě počkat“ odejde nová ještě týž den: stažená zákazníkovi nic neřekla |
 * | první připomínka v den lhůty odešla | po „Ještě počkat“ druhá týž den neodejde (`SAME_TODAY`), další den ano |
 * | po „Ještě počkat“ tah jiné firmy pošle připomínku k tomu termínu | odmítnuto (`NOT_AWAITING`), nic neodešlo v žádné firmě |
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

/** Myslící tah nad místností zákazníka scény, který zavolá šablonu `$template` k termínu `$appointment`; vrátí model. */
function reminderThought(Appointments $scene, string $template, string $appointment): FakeModel
{
    WatcherThoughts::cue($scene);

    return WatcherThoughts::think($scene, Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => $template, 'claims' => [['kind' => 'appointment', 'id' => $appointment]]], id: 'call_reminder'));
}

/** Jediná zpráva se šablonou `$template` v místnosti zákazníka. */
function reminderQueued(Appointments $scene, string $template): RoomMessage
{
    $messages = array_values(array_filter(Outbound::outgoing($scene->company, WatcherThoughts::room($scene)), fn (RoomMessage $message) => $message->template === $template));
    expect($messages)->toHaveCount(1);

    return $messages[0];
}

it('firma pracuje v sobotu: Bára připomene termín k sobotní lhůtě v sobotu a zpráva platí do lhůty', function () {
    // Povolená jen oblast termínů: připomínka patří do ní, ne do oblasti zpráv.
    GrantedAreas::install(granted: true, onlyType: AppointmentsArea::class);
    Outbound::at('2026-11-13 10:00');
    $scene = Appointments::scene();
    CompanyActions::run($scene->company, new SetCalendarSettings(array_fill(1, 6, [['08:00', '16:00']]), Appointments::SURVEY_MINUTES, 1));
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-16 09:00'));
    Outbound::at('2026-11-14 10:00');
    Appointments::timers();
    app(EventConsumers::class)->run();

    reminderThought($scene, ReminderTemplate::NAME, $id);
    Outbound::dispatch('2026-11-14 10:01');
    $sent = Outbound::message($scene->company, reminderQueued($scene, ReminderTemplate::NAME)->id);

    expect($scene->events('appointment.hold_expiring'))->toHaveCount(1)
        ->and([$sent->status, $sent->status_reason])->toBe([OutboundStatus::Sent, null])
        ->and($sent->send_window)->toBe('weekends')
        ->and($sent->ai_disclosure)->toBeTrue()
        ->and($sent->channel)->toBe('sms')
        ->and($sent->body)->toBe('Dobrý den, jsem Bára, AI asistentka řemeslníka. Připomínám nabídnutý termín pondělí 16. 11. v 9:00. Hodí se vám? Potvrďte ho prosím, ať ho můžu držet.')
        ->and(Outbound::zulu($sent->valid_until))->toBe('2026-11-14 11:00')
        ->and(AppointmentMessageKey::awaitingOf((string) $sent->idempotency_key))->toBe([Str::lower($id), Side::Customer, $scene->load($id)->version]);
});

it('bez povolené oblasti termínů vznikne karta pro řemeslníka a zákazníkovi nic neodejde', function () {
    GrantedAreas::install();
    Outbound::at('2026-11-09 10:00');
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    Outbound::at('2026-11-10 09:00');

    reminderThought($scene, ReminderTemplate::NAME, $id);
    $cards = CompanyContext::run($scene->company->id, fn () => Proposal::query()->whereNotNull('turn_id')->where('type', 'approval')->get()->all());

    expect($cards)->toHaveCount(1)
        ->and($cards[0]->payload['command']['input']['reply']['template'])->toBe(ReminderTemplate::NAME)
        ->and(Outbound::outgoing($scene->company, WatcherThoughts::room($scene)))->toBe([]);
});

it('řemeslník kartu s připomínkou schválí a termín se nezmění: připomínka odejde', function () {
    GrantedAreas::install();
    Outbound::at('2026-11-09 10:00');
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    Outbound::at('2026-11-10 09:00');

    reminderThought($scene, ReminderTemplate::NAME, $id);
    $card = CompanyContext::run($scene->company->id, fn () => Proposal::query()->whereNotNull('turn_id')->where('type', 'approval')->sole());
    Proposals::answer($scene->company, Proposals::tradesman($scene->company), $card->id, ['decision' => 'approve']);
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);
    $queued = reminderQueued($scene, ReminderTemplate::NAME);
    Outbound::dispatch('2026-11-10 09:01');

    expect(AppointmentMessageKey::awaitingOf((string) $queued->idempotency_key))->toBe([Str::lower($id), Side::Customer, $scene->load($id)->version])
        ->and(Outbound::message($scene->company, $queued->id))->status->toBe(OutboundStatus::Sent);
});

it('připomínka čeká na ráno a zákazník mezitím termín potvrdí: neodejde', function () {
    GrantedAreas::install(granted: true);
    Outbound::at('2026-11-09 10:00');
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    Outbound::at('2026-11-09 21:30');

    reminderThought($scene, ReminderTemplate::NAME, $id);
    $queued = reminderQueued($scene, ReminderTemplate::NAME);
    Outbound::at('2026-11-09 21:45');
    Appointments::ok($scene->confirm($scene->customer(), $id));
    Outbound::dispatch('2026-11-10 09:00');

    expect($queued->held_until)->not->toBeNull()
        ->and($scene->load($id)->state)->toBe(AppointmentState::Agreed)
        ->and(Outbound::message($scene->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('appointment_not_awaiting');
});

it('„pořád ověřuju“ čeká na ráno a řemeslník mezitím termín potvrdí: neodejde', function () {
    GrantedAreas::install(granted: true);
    Outbound::at('2026-11-09 10:00');
    $scene = Appointments::scene();
    $id = $scene->held($scene->customer(), Appointments::slot('2026-11-11 09:00'));
    $version = $scene->load($id)->version;
    Outbound::at('2026-11-09 21:30');

    reminderThought($scene, StillConfirmingTemplate::NAME, $id);
    $queued = reminderQueued($scene, StillConfirmingTemplate::NAME);
    Outbound::at('2026-11-09 21:45');
    Appointments::ok($scene->confirm($scene->tradesman(), $id));
    Outbound::dispatch('2026-11-10 09:00');

    expect(AppointmentMessageKey::awaitingOf((string) $queued->idempotency_key))->toBe([Str::lower($id), Side::Tradesman, $version])
        ->and(Outbound::message($scene->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('appointment_not_awaiting');
});

it('připomínka k termínu, který čeká na řemeslníka, neodejde: model se dozví proč', function () {
    GrantedAreas::install(granted: true);
    Outbound::at('2026-11-09 10:00');
    $scene = Appointments::scene();
    $id = $scene->held($scene->customer(), Appointments::slot('2026-11-11 09:00'));

    $model = reminderThought($scene, ReminderTemplate::NAME, $id);

    expect(ReplyTurns::results($model)[0][0])->toContain(sprintf(ConfirmReminderOffer::NOT_AWAITING, $id))
        ->and(Outbound::outgoing($scene->company, WatcherThoughts::room($scene)))->toBe([]);
});

it('lhůta na potvrzení už uplynula (časovač ještě neběžel): připomínka neodejde', function () {
    GrantedAreas::install(granted: true);
    Outbound::at('2026-11-09 10:00');
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    Outbound::at('2026-11-10 12:01');

    $model = reminderThought($scene, ReminderTemplate::NAME, $id);

    expect($scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and(ReplyTurns::results($model)[0][0])->toContain(sprintf(ConfirmReminderOffer::NOT_AWAITING, $id))
        ->and(Outbound::outgoing($scene->company, WatcherThoughts::room($scene)))->toBe([]);
});

it('připomínka čeká na ráno a termín se mezitím změní: zpráva se starým časem neodejde', function (Closure $change) {
    GrantedAreas::install(granted: true);
    Outbound::at('2026-11-09 10:00');
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    Outbound::at('2026-11-09 21:30');

    reminderThought($scene, ReminderTemplate::NAME, $id);
    $queued = reminderQueued($scene, ReminderTemplate::NAME);
    Outbound::at('2026-11-09 21:45');
    $state = $change($scene, $id);
    Outbound::dispatch('2026-11-10 09:00');

    expect($scene->load($id)->state)->toBe($state)
        ->and(Outbound::message($scene->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('appointment_not_awaiting');
})->with([
    'řemeslník změní čas nabídky' => [function (Appointments $scene, string $id): AppointmentState {
        Appointments::ok($scene->propose($scene->tradesman(), $id, Appointments::slot('2026-11-12 14:00')));

        return AppointmentState::AwaitingCustomer;
    }],
    'zákazník navrhne jiný čas' => [function (Appointments $scene, string $id): AppointmentState {
        Appointments::ok($scene->propose($scene->customer(), $id, Appointments::slot('2026-11-12 14:00')));

        return AppointmentState::AwaitingTradesman;
    }],
    'kolo tam a zpět' => [function (Appointments $scene, string $id): AppointmentState {
        Appointments::ok($scene->propose($scene->customer(), $id, Appointments::slot('2026-11-12 14:00')));
        Appointments::ok($scene->propose($scene->tradesman(), $id, Appointments::slot('2026-11-13 09:00')));

        return AppointmentState::AwaitingCustomer;
    }],
    'řemeslník nabídku uvolní' => [function (Appointments $scene, string $id): AppointmentState {
        Appointments::ok($scene->release($scene->tradesman(), $id));

        return AppointmentState::Released;
    }],
]);

it('„pořád ověřuju“ čeká na ráno a zákazník mezitím navrhne jiný čas: slib se starým termínem neodejde', function () {
    GrantedAreas::install(granted: true);
    Outbound::at('2026-11-09 10:00');
    $scene = Appointments::scene();
    $id = $scene->held($scene->customer(), Appointments::slot('2026-11-11 09:00'));
    Outbound::at('2026-11-09 21:30');

    reminderThought($scene, StillConfirmingTemplate::NAME, $id);
    $queued = reminderQueued($scene, StillConfirmingTemplate::NAME);
    Outbound::at('2026-11-09 21:45');
    Appointments::ok($scene->propose($scene->customer(), $id, Appointments::slot('2026-11-12 14:00')));
    Outbound::dispatch('2026-11-10 09:00');

    expect($scene->load($id)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and(Outbound::message($scene->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('appointment_not_awaiting');
});

it('zprávu k termínu bez strany v klíči přeověření čekajícího termínu nechá být', function () {
    Outbound::at('2026-11-09 10:00');
    $scene = Appointments::scene();
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    $message = new RoomMessage(['idempotency_key' => AppointmentMessageKey::of('turn:call', $id)]);

    expect(AppointmentMessageKey::awaitingOf((string) $message->idempotency_key))->toBeNull()
        ->and(CompanyContext::run($scene->company->id, fn () => app(StillAwaitingRecheck::class)->stillValid($message)))->toBeTrue();
});

it('obnovený tah nad termínem, který se mezitím změnil: druhá připomínka nevznikne a stará se stáhne (review #1330 kolo 2, L2)', function () {
    GrantedAreas::install(granted: true);
    Outbound::at('2026-11-09 10:00');
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    Outbound::at('2026-11-09 21:30');
    reminderThought($scene, ReminderTemplate::NAME, $id);
    $queued = reminderQueued($scene, ReminderTemplate::NAME);
    Outbound::at('2026-11-09 21:45');
    Appointments::ok($scene->propose($scene->tradesman(), $id, Appointments::slot('2026-11-12 14:00')));

    // Totéž volání téhož kroku tahu, jako když se tah po pádu obnoví: klíč kroku je ten, pod kterým zpráva vznikla.
    $turn = CompanyContext::run($scene->company->id, fn () => TurnRecord::query()->sole()->turn());
    $runKey = collect(range(0, 5))->map(fn (int $seq) => TurnKey::call($turn->id, $seq, 0))
        ->first(fn (string $key) => str_starts_with((string) $queued->idempotency_key, TurnKey::template($key)));
    $call = new ToolCall('call_reminder', SendCustomerTemplateTool::NAME, json_encode(['template_id' => ReminderTemplate::NAME, 'claims' => [['kind' => 'appointment', 'id' => $id]]], JSON_THROW_ON_ERROR));
    $outcome = app(SendCustomerTemplateTool::class)->run($call, new ToolRun($turn, (string) $runKey, Actor::assistant($scene->company->id)));
    Outbound::dispatch('2026-11-10 09:00');

    expect($runKey)->toBeString()
        ->and($outcome->text)->toBe(SendCustomerTemplateTool::ALREADY_SENT)
        ->and(array_filter(Outbound::outgoing($scene->company, WatcherThoughts::room($scene)), fn (RoomMessage $message) => $message->template === ReminderTemplate::NAME))->toHaveCount(1)
        ->and(Outbound::message($scene->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('appointment_not_awaiting');
});

/** Podržení pro zákazníka na pátek 13. 11. v 9:00 z pondělí 9. 11. 10:00: lhůta na potvrzení je úterý 10. 11. 12:00. */
function fridayOffer(): array
{
    GrantedAreas::install(granted: true);
    Outbound::at('2026-11-09 10:00');
    $scene = Appointments::scene();

    return [$scene, $scene->held($scene->tradesman(), Appointments::slot('2026-11-13 09:00'))];
}

/** Lhůta uplynula (úterý 12:01, otázka „Uvolnit, nebo ještě počkat?“) a řemeslník ve 13:00 zvolí „Ještě počkat“: nová lhůta je středa 12:00. */
function waitLonger(Appointments $scene, string $id): void
{
    Outbound::dispatch('2026-11-10 12:01');
    Appointments::timers();
    Appointments::timers();
    // Otázku dostane jen řemeslník s „zeptej se“ u termínů; s povolenou oblastí by Bára termín uvolnila sama (#231).
    GrantedAreas::$granted = false;
    app(EventConsumers::class)->run();
    GrantedAreas::$granted = true;
    Outbound::at('2026-11-10 13:00');
    Appointments::ok($scene->extend($scene->tradesman(), $id));
}

it('po „ještě počkat“ pošle Bára novou připomínku s novou lhůtou; opakované volání druhou nepřidá', function () {
    [$scene, $id] = fridayOffer();
    reminderThought($scene, ReminderTemplate::NAME, $id);
    Outbound::dispatch('2026-11-09 10:02');
    $first = reminderQueued($scene, ReminderTemplate::NAME);
    waitLonger($scene, $id);

    Outbound::at('2026-11-10 13:05');
    reminderThought($scene, ReminderTemplate::NAME, $id);
    $reminders = array_values(array_filter(Outbound::outgoing($scene->company, WatcherThoughts::room($scene)), fn (RoomMessage $message) => $message->template === ReminderTemplate::NAME));
    $second = collect($reminders)->firstOrFail(fn (RoomMessage $message) => $message->id !== $first->id);
    // Totéž volání téhož kroku tahu, jako když se tah po pádu obnoví.
    $turn = CompanyContext::run($scene->company->id, fn () => TurnRecord::query()->latest('created_at')->firstOrFail()->turn());
    $runKey = collect(range(0, 5))->map(fn (int $seq) => TurnKey::call($turn->id, $seq, 0))
        ->first(fn (string $key) => str_starts_with((string) $second->idempotency_key, TurnKey::template($key)));
    $call = new ToolCall('call_reminder', SendCustomerTemplateTool::NAME, json_encode(['template_id' => ReminderTemplate::NAME, 'claims' => [['kind' => 'appointment', 'id' => $id]]], JSON_THROW_ON_ERROR));
    $outcome = app(SendCustomerTemplateTool::class)->run($call, new ToolRun($turn, (string) $runKey, Actor::assistant($scene->company->id)));
    Outbound::dispatch('2026-11-10 13:07');

    expect($scene->load($id))->state->toBe(AppointmentState::AwaitingCustomer)->hold_extended_at->not->toBeNull()
        ->and(Outbound::zulu($scene->load($id)->hold_expires_at))->toBe('2026-11-11 11:00')
        ->and([Outbound::message($scene->company, $first->id)->status, Outbound::zulu($first->valid_until)])->toBe([OutboundStatus::Sent, '2026-11-10 11:00'])
        ->and($reminders)->toHaveCount(2)
        ->and($outcome->text)->toBe(SendCustomerTemplateTool::QUEUED)
        ->and(array_filter(Outbound::outgoing($scene->company, WatcherThoughts::room($scene)), fn (RoomMessage $message) => $message->template === ReminderTemplate::NAME))->toHaveCount(2)
        ->and(Outbound::message($scene->company, $second->id))->status->toBe(OutboundStatus::Sent)
        ->body->toEndWith('Připomínám nabídnutý termín pátek 13. 11. v 9:00. Hodí se vám? Potvrďte ho prosím, ať ho můžu držet.')
        ->and(Outbound::zulu($second->valid_until))->toBe('2026-11-11 11:00')
        ->and(AppointmentMessageKey::awaitingOf((string) $second->idempotency_key))->toBe([Str::lower($id), Side::Customer, $scene->load($id)->version]);
});

it('připomínka se po lhůtě stáhla neodeslaná: po „ještě počkat“ odejde nová ještě týž den', function (string $queuedAt) {
    [$scene, $id] = fridayOffer();
    // Čeká na okno; fronta ji převezme až po lhůtě, takže ji stáhne (`past_valid_until`) a zákazník nic nedostal.
    Outbound::at($queuedAt);
    reminderThought($scene, ReminderTemplate::NAME, $id);
    $first = reminderQueued($scene, ReminderTemplate::NAME);
    waitLonger($scene, $id);

    Outbound::at('2026-11-10 13:05');
    reminderThought($scene, ReminderTemplate::NAME, $id);
    Outbound::dispatch('2026-11-10 13:07');
    $second = collect(Outbound::outgoing($scene->company, WatcherThoughts::room($scene)))->filter(fn (RoomMessage $message) => $message->template === ReminderTemplate::NAME && $message->id !== $first->id)->values();

    expect(Outbound::message($scene->company, $first->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('past_valid_until')
        ->and($second)->toHaveCount(1)
        ->and($second[0]->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::zulu($second[0]->valid_until))->toBe('2026-11-11 11:00');
})->with(['zařazená večer před lhůtou' => ['2026-11-09 21:30'], 'zařazená v den lhůty' => ['2026-11-10 07:00']]);

it('připomínka v den lhůty odešla: po „ještě počkat“ druhá týž den neodejde, další den ano', function () {
    [$scene, $id] = fridayOffer();
    Outbound::at('2026-11-10 09:00');
    reminderThought($scene, ReminderTemplate::NAME, $id);
    Outbound::dispatch('2026-11-10 09:02');
    $first = reminderQueued($scene, ReminderTemplate::NAME);
    waitLonger($scene, $id);

    Outbound::at('2026-11-10 13:05');
    $sameDay = reminderThought($scene, ReminderTemplate::NAME, $id);
    Outbound::at('2026-11-11 09:00');
    reminderThought($scene, ReminderTemplate::NAME, $id);
    Outbound::dispatch('2026-11-11 09:02');
    $reminders = collect(Outbound::outgoing($scene->company, WatcherThoughts::room($scene)))->filter(fn (RoomMessage $message) => $message->template === ReminderTemplate::NAME)->values();

    expect(Outbound::message($scene->company, $first->id))->status->toBe(OutboundStatus::Sent)
        ->and(ReplyTurns::results($sameDay)[0][0])->toStartWith(sprintf(TemplateGuards::SAME_TODAY, ReminderTemplate::NAME))
        ->and($reminders->map(fn (RoomMessage $message) => [$message->status, $message->local_date])->all())->toBe([[OutboundStatus::Sent, '2026-11-10'], [OutboundStatus::Sent, '2026-11-11']]);
});

it('připomínka po „ještě počkat“ drží hranici firmy: k termínu jiné firmy neodejde nic', function () {
    [$scene, $id] = fridayOffer();
    $other = Appointments::scene(Companies::create('Novák instalace'), '777999888');
    waitLonger($scene, $id);
    BlindFake::knows($id, 'test izolace: id termínu jiné firmy, které nástroj má odmítnout; posílá ho schválně');

    Outbound::at('2026-11-10 13:05');
    $model = reminderThought($other, ReminderTemplate::NAME, $id);

    expect(ReplyTurns::results($model)[0][0])->toContain(sprintf(ConfirmReminderOffer::NOT_AWAITING, $id))
        ->and(Outbound::outgoing($other->company, WatcherThoughts::room($other)))->toBe([])
        ->and(Outbound::outgoing($scene->company, WatcherThoughts::room($scene)))->toBe([]);
});
