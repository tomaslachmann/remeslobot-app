<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Appointments\Consumers\CustomerConfirmations;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\Actions\UnassignRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\DatabaseClock;
use App\Support\Time\TimeRange;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Termín potvrzený z karty (#673): Bára čas podrží a řekne, že to ověří, řemeslník ho potvrdí a
 * zákazník dostane potvrzení šablonou přes hranici odchozích zpráv. Model je fake, zbytek je skutečný.
 * „Teď“ je pondělí 9. 11. 2026 10:00. Konzument začíná od nasazení, proto první běh ještě před scénou.
 */
uses(CleanDatabase::class);

const CONFIRMED_THURSDAY = 've čtvrtek 12. listopadu v 11:00';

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

/** Bára v tahu zákazníka čas podrží a řekne, že to ověří; vrátí ID termínu. */
function heldByBara(Appointments $scene, TimeRange $slot, string $kind = 'survey'): string
{
    FakeModel::swap([HoldTurns::call(HoldTurns::input($slot, $scene->jobId, kind: $kind)), ReplyTurns::call('Ověřím to s řemeslníkem a ozvu se vám.'), ReplyTurns::checkPasses()]);
    Turns::run($scene->company, HoldTurns::room($scene));
    HoldTurns::consumers();

    return HoldTurns::appointments($scene)[0]->id;
}

/** Řemeslník ťukne na kartě Potvrdit. */
function confirmOnCard(Appointments $scene): void
{
    $card = CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('type', 'question')->where('status', 'pending')->orderBy('id')->firstOrFail());
    Proposals::answer($scene->company, $scene->workerId, $card->id, ['option' => 'confirm']);
    HoldTurns::consumers();
}

/** @return list<RoomMessage> potvrzení termínu ve všech místnostech firmy */
function confirmations(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => array_values(RoomMessage::query()->where('template', 'appointment_confirmed')->orderBy('created_at')->get()->all()));
}

/** @return list<string> zprávy řemeslníkovi, že se potvrzení nedoručilo */
function undeliveredNotices(Appointments $scene): array
{
    return array_values(array_filter(array_map(fn (Proposal $notice) => $notice->payload['text'], $scene->proposals('notice')), fn (string $text) => str_contains($text, 'ještě neví')));
}

it('čtvrtek 11:00: Bára řekne, že to ověří, řemeslník potvrdí a zákazník dostane potvrzení se správným časem', function () {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    $id = heldByBara($scene, Appointments::slot('2026-11-12 11:00'));

    expect($scene->load($id)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and(array_map(fn (RoomMessage $message) => $message->body, Outbound::outgoing($scene->company, $room)))->toBe(['Ověřím to s řemeslníkem a ozvu se vám.'])
        ->and(confirmations($scene))->toBe([]);

    confirmOnCard($scene);
    [$confirmation] = confirmations($scene);

    expect($scene->load($id)->state)->toBe(AppointmentState::Agreed)
        ->and($confirmation->room_id)->toBe($room)
        ->and($confirmation->body)->toContain(CONFIRMED_THURSDAY)
        ->and($confirmation->initiated_by)->toBe(InitiatedBy::Assistant)
        ->and($confirmation->status)->toBe(OutboundStatus::Queued);

    Outbound::dispatch('2026-11-09 10:02');

    $sent = Rooms::message($scene->company, $confirmation->id);
    expect($sent->status)->not->toBe(OutboundStatus::Queued)
        ->and($sent->body)->toBe('Dobrý den. Tak jsem to ověřila a platí to: '.CONFIRMED_THURSDAY.' s vámi počítáme. Kdyby se vám to přestalo hodit, stačí mi napsat.');
});

it('opakované zpracování události druhou zprávu nepošle', function () {
    $scene = Appointments::scene();
    heldByBara($scene, Appointments::slot('2026-11-12 11:00'));
    confirmOnCard($scene);
    $event = CompanyContext::run($scene->company->id, fn () => StoredEvent::fromRow(DB::table('domain_events')->where('type', 'appointment.agreed')->first(), app(EventTypes::class)));

    foreach ([1, 2] as $ignored) {
        CompanyContext::run($scene->company->id, fn () => app(CustomerConfirmations::class)->handle($event));
    }

    expect(confirmations($scene))->toHaveCount(1);
});

it('termín domluvený před prvním během konzumenta potvrzení nedostane', function () {
    $scene = Appointments::scene();
    $id = heldByBara($scene, Appointments::slot('2026-11-12 11:00'));
    Appointments::ok($scene->confirm($scene->tradesman(), $id));
    // Nasazení: konzument ještě nikdy neběžel a kurzor nemá.
    DB::connection(Connections::OWNER)->table('event_consumers')->where('name', 'appointments.customer_confirmations')->delete();

    HoldTurns::consumers();

    expect(confirmations($scene))->toBe([]);
});

it('termín, který Bára nepodržela, se zákazníkovi nepotvrzuje', function () {
    $scene = Appointments::scene();
    $customerHold = $scene->held($scene->customer(), Appointments::slot('2026-11-12 09:00'));
    Appointments::ok($scene->confirm($scene->tradesman(), $customerHold));
    $offer = $scene->held($scene->tradesman(), Appointments::slot('2026-11-13 09:00'));
    Appointments::ok($scene->confirm($scene->customer(), $offer));
    HoldTurns::consumers();

    expect(confirmations($scene))->toBe([]);
});

it('s povolenou oblastí je podržení rovnou domluvené a šablona se neposílá, Bára to řekla v tahu', function () {
    GrantedAreas::install(true);
    $scene = Appointments::scene();
    HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-12 11:00'), $scene->jobId));
    HoldTurns::consumers();

    expect(HoldTurns::appointments($scene)[0]->state)->toBe(AppointmentState::Agreed)
        ->and(confirmations($scene))->toBe([]);
});

it('zákazník v režimu „mluvím jen já“ potvrzení nedostane a řemeslník se to dozví', function () {
    $scene = Appointments::scene();
    heldByBara($scene, Appointments::slot('2026-11-12 11:00'));
    Outbound::silent($scene->company, $scene->customerId);

    confirmOnCard($scene);

    expect(confirmations($scene))->toBe([])
        ->and(undeliveredNotices($scene))->toHaveCount(1)
        ->and(app(EventConsumers::class)->blocked())->toBe([]);
});

it('termín zrušený dřív, než konzument doběhne, se zákazníkovi nepotvrdí', function () {
    $scene = Appointments::scene();
    $id = heldByBara($scene, Appointments::slot('2026-11-12 11:00'));
    Appointments::ok($scene->confirm($scene->tradesman(), $id));
    Appointments::ok($scene->cancel($scene->tradesman(), $id));

    HoldTurns::consumers();

    expect(confirmations($scene))->toBe([]);
});

it('termín zrušený v okně na vrácení zpráva neopustí', function () {
    $scene = Appointments::scene();
    $id = heldByBara($scene, Appointments::slot('2026-11-12 11:00'));
    confirmOnCard($scene);
    [$confirmation] = confirmations($scene);

    Appointments::ok($scene->cancel($scene->tradesman(), $id));
    Outbound::dispatch('2026-11-09 10:02');

    expect(Rooms::message($scene->company, $confirmation->id))
        ->status->toBe(OutboundStatus::Withdrawn)
        ->status_reason->toBe('appointment_not_agreed');
});

it('čekající přesun zastaví potvrzení původního času', function () {
    $scene = Appointments::scene();
    $id = heldByBara($scene, Appointments::slot('2026-11-12 11:00'));
    confirmOnCard($scene);
    [$confirmation] = confirmations($scene);

    Appointments::ok($scene->propose($scene->tradesman(), $id, Appointments::slot('2026-11-13 09:00')));
    Outbound::dispatch('2026-11-09 10:02');

    expect($scene->load($id)->state)->toBe(AppointmentState::Agreed)
        ->and(Rooms::message($scene->company, $confirmation->id))
        ->status->toBe(OutboundStatus::Withdrawn)
        ->status_reason->toBe('appointment_not_agreed');
});

it('sobotní potvrzení termínu na pondělí 8:00 odejde hned v sobotu', function () {
    Outbound::at('2026-11-12 10:00');
    $scene = Appointments::scene();
    heldByBara($scene, Appointments::slot('2026-11-16 08:00'));
    Outbound::at('2026-11-14 10:00');

    confirmOnCard($scene);
    [$confirmation] = confirmations($scene);
    Outbound::dispatch('2026-11-14 10:02');

    expect($confirmation->send_window)->toBe('weekends')
        ->and($confirmation->held_until)->toBeNull()
        ->and(Rooms::message($scene->company, $confirmation->id)->status)->not->toBe(OutboundStatus::Queued)
        ->and(Rooms::message($scene->company, $confirmation->id)->status)->not->toBe(OutboundStatus::Withdrawn)
        ->and(undeliveredNotices($scene))->toBe([]);
});

it('potvrzení, které do začátku termínu odejít nemůže: řemeslník to ví hned a zákazníkovi nic neodejde', function () {
    $scene = Appointments::scene();
    heldByBara($scene, Appointments::slot('2026-11-12 08:00'));
    // Okno otevře až v pátek, termín začíná ve čtvrtek ráno.
    Outbound::window($scene->company, [5 => [['08:00', '18:00']], 6 => [], 7 => []], $scene->tradesman());
    Outbound::at('2026-11-09 19:00');

    confirmOnCard($scene);
    [$confirmation] = confirmations($scene);

    expect(Outbound::zulu($confirmation->held_until))->toBe('2026-11-12 07:00')
        ->and(undeliveredNotices($scene))->toBe(['Zákazník ještě neví, že termín ve čtvrtek 12. listopadu v 8:00 platí, a ode mě se to do začátku nedozví. Napiš nebo zavolej, ať to ví.']);

    Outbound::dispatch('2026-11-12 08:00');
    HoldTurns::consumers();

    expect(Rooms::message($scene->company, $confirmation->id))
        ->status->toBe(OutboundStatus::Withdrawn)
        ->status_reason->toBe('past_valid_until')
        ->and(array_filter(Outbound::sms(), fn (array $sms) => str_contains($sms['text'], 'platí to')))->toBe([])
        ->and(undeliveredNotices($scene))->toHaveCount(1);
});

it('změna jména mezi zařazením a stažením nezasekne konzumenta a zpráva řemeslníkovi je jedna', function () {
    $scene = Appointments::scene();
    heldByBara($scene, Appointments::slot('2026-11-12 08:00'));
    Outbound::window($scene->company, [5 => [['08:00', '18:00']], 6 => [], 7 => []], $scene->tradesman());
    Outbound::at('2026-11-09 19:00');
    confirmOnCard($scene);
    expect(undeliveredNotices($scene))->toHaveCount(1);

    DB::connection(Connections::OWNER)->table('persons')->where('id', $scene->customerId)->update(['display_name' => 'Jan Novák']);
    Outbound::dispatch('2026-11-12 08:00');
    HoldTurns::consumers();

    expect(undeliveredNotices($scene))->toHaveCount(1)
        ->and(app(EventConsumers::class)->blocked())->toBe([]);
});

it('zakázaný víkend: řemeslník se to dozví hned a Bára mu nic neslíbí napevno', function () {
    Outbound::at('2026-11-12 10:00');
    $scene = Appointments::scene();
    heldByBara($scene, Appointments::slot('2026-11-16 08:00'));
    $hours = [['08:00', '18:00']];
    Outbound::window($scene->company, [1 => $hours, 2 => $hours, 3 => $hours, 4 => $hours, 5 => $hours, 6 => [], 7 => []], $scene->tradesman());
    Outbound::at('2026-11-14 10:00');

    confirmOnCard($scene);

    expect(Outbound::zulu(confirmations($scene)[0]->held_until))->toBe('2026-11-16 07:00')
        ->and(undeliveredNotices($scene))->toBe(['Zákazník ještě neví, že termín v pondělí 16. listopadu v 8:00 platí. Ode mě se to včas dozví, jen když mi dovolíš psát i o víkendu. Zvlášť se tě na to ptám. Jinak napiš nebo zavolej, ať to ví.'])
        ->and(HoldTurns::questions($scene))->toContain('weekend_reminders');
});

it('zákazník bez místnosti: potvrzení není kam poslat a řemeslník se to dozví', function () {
    $scene = Appointments::scene();
    heldByBara($scene, Appointments::slot('2026-11-12 11:00'));
    DB::connection(Connections::OWNER)->table('jobs')->where('id', $scene->jobId)->update(['customer_person_id' => People::create($scene->company, null, '+420602111333')]);

    confirmOnCard($scene);

    expect(confirmations($scene))->toBe([])
        ->and(undeliveredNotices($scene))->toHaveCount(1)
        ->and(app(EventConsumers::class)->blocked())->toBe([]);
});

it('vypnuté zahajování zpráv: zpráva se nezařadí a řemeslník se to dozví', function () {
    $scene = Appointments::scene();
    heldByBara($scene, Appointments::slot('2026-11-12 11:00'));
    Outbound::window($scene->company, [1 => [], 2 => [], 3 => [], 4 => [], 5 => [], 6 => [], 7 => []], $scene->tradesman());

    confirmOnCard($scene);

    expect(confirmations($scene))->toBe([])
        ->and(undeliveredNotices($scene))->toHaveCount(1)
        ->and(app(EventConsumers::class)->blocked())->toBe([]);
});

it('zákazník nemá kam psát: zpráva se nedoručí a řemeslník se to dozví', function () {
    $scene = Appointments::scene();
    heldByBara($scene, Appointments::slot('2026-11-12 11:00'));
    confirmOnCard($scene);
    [$confirmation] = confirmations($scene);
    People::unreachable($scene->customerId);

    Outbound::dispatch('2026-11-09 10:02');
    HoldTurns::consumers();

    expect(Rooms::message($scene->company, $confirmation->id)->status)->toBe(OutboundStatus::Failed)
        ->and(undeliveredNotices($scene))->toHaveCount(1)
        ->and(app(EventConsumers::class)->blocked())->toBe([]);
});

it('zahajování vypnuté až ve frontě: zpráva se stáhne a řemeslník se to dozví', function () {
    $scene = Appointments::scene();
    heldByBara($scene, Appointments::slot('2026-11-12 11:00'));
    confirmOnCard($scene);
    [$confirmation] = confirmations($scene);
    expect(undeliveredNotices($scene))->toBe([]);

    Outbound::window($scene->company, [1 => [], 2 => [], 3 => [], 4 => [], 5 => [], 6 => [], 7 => []], $scene->tradesman());
    Outbound::dispatch('2026-11-09 10:02');
    HoldTurns::consumers();

    expect(Rooms::message($scene->company, $confirmation->id)->status_reason)->toBe('initiation_closed')
        ->and(undeliveredNotices($scene))->toHaveCount(1);
});

it('potvrzení ve 17:59 na zítřek 8:00: okno se zavře během vrácení a řemeslník to ví hned', function () {
    $scene = Appointments::scene();
    heldByBara($scene, Appointments::slot('2026-11-12 08:00'));
    $hours = [['08:00', '18:00']];
    Outbound::window($scene->company, [1 => $hours, 2 => $hours, 3 => $hours, 4 => $hours, 5 => $hours, 6 => [], 7 => []], $scene->tradesman());
    Outbound::at('2026-11-11 17:59');

    confirmOnCard($scene);

    expect(confirmations($scene)[0]->held_until)->toBeNull()
        ->and(undeliveredNotices($scene))->toBe(['Zákazník ještě neví, že termín ve čtvrtek 12. listopadu v 8:00 platí, a ode mě se to do začátku nedozví. Napiš nebo zavolej, ať to ví.']);
});

it('opakovaný pokus po zrušení termínu se řemeslníka na „Poslat i tak?“ neptá', function () {
    $scene = Appointments::scene();
    $id = heldByBara($scene, Appointments::slot('2026-11-12 11:00'));
    confirmOnCard($scene);
    [$confirmation] = confirmations($scene);
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $confirmation->id)->update(['attempt' => 2]);
    expect($scene->cancel($scene->tradesman(), $id)->ok())->toBeTrue();

    Outbound::dispatch('2026-11-09 10:02');
    HoldTurns::consumers();

    expect(Rooms::message($scene->company, $confirmation->id)->status_reason)->toBe('appointment_not_agreed')
        ->and(array_column(HoldTurns::otherProposals($scene), 0))->not->toContain('approval');
});

it('okno se změnilo až ve frontě: řemeslník se to dozví při stažení', function () {
    $scene = Appointments::scene();
    heldByBara($scene, Appointments::slot('2026-11-12 08:00'));
    Outbound::at('2026-11-09 19:00');
    confirmOnCard($scene);
    [$confirmation] = confirmations($scene);
    expect(undeliveredNotices($scene))->toBe([]);

    Outbound::window($scene->company, [5 => [['08:00', '18:00']], 6 => [], 7 => []], $scene->tradesman());
    Outbound::dispatch('2026-11-12 08:00');
    HoldTurns::consumers();

    expect(Rooms::message($scene->company, $confirmation->id)->status_reason)->toBe('past_valid_until')
        ->and(undeliveredNotices($scene))->toBe(['Zákazník ještě neví, že termín ve čtvrtek 12. listopadu v 8:00 platí. Včas se mi to říct nepodařilo. Napiš nebo zavolej, ať to ví.']);
});

it('termín zrušený ve frontě řemeslníkovi nedoručitelnost nehlásí', function () {
    $scene = Appointments::scene();
    $id = heldByBara($scene, Appointments::slot('2026-11-12 08:00'));
    Outbound::at('2026-11-09 19:00');
    confirmOnCard($scene);
    Appointments::ok($scene->cancel($scene->tradesman(), $id));

    Outbound::window($scene->company, [5 => [['08:00', '18:00']], 6 => [], 7 => []], $scene->tradesman());
    Outbound::dispatch('2026-11-12 08:00');
    HoldTurns::consumers();

    expect(undeliveredNotices($scene))->toBe([]);
});

it('potvrzení v tichých hodinách čeká na ráno', function () {
    $scene = Appointments::scene();
    heldByBara($scene, Appointments::slot('2026-11-12 11:00'));
    Outbound::at('2026-11-09 19:00');

    confirmOnCard($scene);

    expect(Outbound::zulu(confirmations($scene)[0]->held_until))->toBe('2026-11-10 07:00');
});

it('délku práce zákazník neřekl: potvrzení řekne jen začátek', function () {
    $scene = Appointments::scene();
    heldByBara($scene, Appointments::slot('2026-11-12 11:00', 240), 'work');
    confirmOnCard($scene);

    expect(HoldTurns::appointments($scene)[0]->kind)->toBe(AppointmentKind::Work)
        ->and(confirmations($scene)[0]->body)->toContain(CONFIRMED_THURSDAY)
        ->and(confirmations($scene)[0]->body)->not->toContain('15:00');
});

it('místnost přiřazená mezi podržením a potvrzením: potvrzení jde do místnosti zákazníka', function () {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    heldByBara($scene, Appointments::slot('2026-11-12 11:00'));
    $hidden = Rooms::receive($scene->company, new IncomingMessage('sms', 'test', 'first', 'Jen se ptám.', conversationKey: 'hidden'));
    expect(CompanyActions::run($scene->company, new AssignRoom((string) $hidden->roomId, $scene->customerId))->ok())->toBeTrue();

    confirmOnCard($scene);

    expect(confirmations($scene))->toHaveCount(1)
        ->and(confirmations($scene)[0]->room_id)->toBe($room);
});

it('vrácené přiřazení uvolní podržení a zákazník potvrzení nedostane', function () {
    // Vrácení porovná čas tahu (`created_at` z `now()` databáze) se svým okamžikem (`app_clock()`); zastavené
    // hodiny databáze (#756 A5) sledují jen `app_clock()`, proto tu běží obě.
    DatabaseClock::reset();
    $scene = Appointments::scene();
    $hidden = Rooms::receive($scene->company, new IncomingMessage('sms', 'test', 'first', 'Jen se ptám.', conversationKey: 'hidden'));
    expect(CompanyActions::run($scene->company, new AssignRoom((string) $hidden->roomId, $scene->customerId))->ok())->toBeTrue();
    Rooms::receive($scene->company, new IncomingMessage('sms', 'test', 'later', 'Mohl by přijet ve čtvrtek v 11?', conversationKey: 'hidden'));
    $id = heldByBara($scene, Appointments::slot('2026-11-12 11:00'));

    $returned = CompanyActions::run($scene->company, new UnassignRoom((string) $hidden->roomId), (string) Str::uuid7(), Actor::tradesman($scene->company->id, $scene->workerId));
    expect($returned->ok())->toBeTrue();
    HoldTurns::consumers();

    expect($scene->load($id)->state)->toBe(AppointmentState::Released)
        ->and($scene->confirm($scene->tradesman(), $id)->ok())->toBeFalse();
    HoldTurns::consumers();

    expect(confirmations($scene))->toBe([]);
});

/*
 * Potvrzení je následek toho, že řemeslník termín potvrdil (`Consent::Cause`, #2537): „u termínů se ptej“ tím zodpověděl,
 * na zákaz psát se ho nikdo nezeptal, ani když se zákaz s jinou dohodou jen střetl.
 */
it('řemeslník termín potvrdí na kartě: „u termínů se ptej“ potvrzení nedrží, „Novákovi sama nepiš“ ano a řemeslník se to dozví', function (array $agreements, int $sent, int $notices) {
    $scene = Appointments::scene();
    HoldTurns::room($scene);
    heldByBara($scene, Appointments::slot('2026-11-12 11:00'));
    foreach ($agreements as [$kind, $scope, $params]) {
        Rules::id(Rules::agree($scene->company, $kind, $scope, $scope === 'person' ? $scene->customerId : null, Rules::COMPOSED, $params));
    }

    confirmOnCard($scene);

    expect(confirmations($scene))->toHaveCount($sent)
        ->and(undeliveredNotices($scene))->toHaveCount($notices);
})->with([
    'u termínů se ptej' => [[['autonomy', 'company', ['level' => 'ask', 'area' => 'appointments']]], 1, 0],
    'Novákovi sama nepiš' => [[['never_initiate', 'person', ['forbids' => true]]], 0, 1],
    'Novákovi sama nepiš proti „termíny jednej sama“ firmy' => [[['autonomy', 'company', ['level' => 'act', 'area' => 'appointments']], ['never_initiate', 'person', ['forbids' => true]]], 0, 1],
]);
