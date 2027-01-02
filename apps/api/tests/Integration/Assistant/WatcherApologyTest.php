<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Actions\ReleaseAppointment;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\EndReason;
use App\Domain\Appointments\Rechecks\SlotsStillFree\SlotsStillFreeRecheck;
use App\Domain\Appointments\Releases\ApologyNoSlotsTemplate;
use App\Domain\Appointments\Releases\ApologyTwoSlotsTemplate;
use App\Domain\Appointments\Templates\AlternativeTimes;
use App\Domain\Appointments\Templates\AppointmentMessageKey;
use App\Domain\Appointments\Templates\SlotsMember;
use App\Domain\Appointments\Waiting\StillConfirmingTemplate;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Context\Dossier\Observations\AppointmentChanges\AppointmentChanges;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AlternativeSlots\AlternativeSlotsTool;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ApologyNoSlots\ApologyNoSlotsOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ApologyTwoSlots\ApologyTwoSlotsOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ReleasedAppointment;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Drawer\Records\RecordAddress;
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
use App\Support\Time\Timezone;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WatcherThoughts;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rules;

/*
 * Omluva po termínu, který nevyšel (#231 část 4): po `appointment.released(expired)` i `released(lost_collision)` se
 * Bára zamyslí a zákazníkovi pošle omluvu se dvěma jinými časy z kalendáře (`apology_two_slots`), nebo bez nich
 * (`apology_no_slots`, rozhodnutí orchestrátora čekající na potvrzení zakladatele). Oblast termínů je povolená; co udělá
 * jiná dohoda, hlídá `AppointmentTemplatesAgreementTest` (#56). Šev 3 s fake modelem nad podnětem,
 * skutečná fronta odchozích zpráv s hodinami databáze. „Teď“ je
 * pondělí 9. 11. 2026 10:00, lhůta na potvrzení úterý 10. 11. 12:00. Jiné časy začínají až dnem, jehož večer před
 * (18:00) je ještě v budoucnu: v úterý 12:01 od středy.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | Bára slíbila „ještě ověřuju“, řemeslník podržení do lhůty nepotvrdil | omluva se dvěma časy odejde; čas, který nevyšel, mezi nimi není; klíč nese uvolněný termín |
 * | podržení prohrálo srážku | omluva se dvěma časy odejde zákazníkovi, který srážku prohrál |
 * | dva jiné časy kalendář nemá, Bára se zeptá řemeslníka | `alternative_slots` bez časů s radou (`FEWER`), `apology_two_slots` odmítnuta (`NO_SLOTS`), po otázce `apology_no_slots` odejde |
 * | dva jiné časy kalendář nemá a otázka chybí | `apology_no_slots` odmítnuta (`TRADESMAN_UNAWARE`, review #1349 S1) |
 * | omluva se dvěma časy čeká na ráno, čas mezitím obsadí | stažená (`offered_slots_taken`), týž den odejde nová s jinými časy, třetí odmítnuta (`SAME_TODAY`, review #1349 S2, L1) |
 * | obnovený tah po změně kalendáře | týž klíč, druhá omluva nevznikne (review #1349 L2) |
 * | přeověření: obsazený první nebo jen druhý čas, i u zprávy s klíčem bez uvolněného termínu | stažená: člena nese řádek zprávy, ne klíč (review #1349 kolo 3 L1) |
 * | přeověření: zpráva s časy bez člena v řádku, nebo s členem jiné firmy | stažená (nejde ověřit); ve firmě toho člena platí |
 * | přeověření: zpráva bez nabízených časů | nechá být |
 * | tvrzení jiných časů přijde obráceně | řádek nese oba časy s konci popořadě |
 * | adresa termínu z `ref` pozorování (`appointments/uuid`), nebo špatný tvar | `alternative_slots` i omluva ji vezmou; špatný tvar `MALFORMED` / `CLAIMS` (živé ověření #1349) |
 * | kalendář má jen jeden jiný čas | `alternative_slots` s radou (`FEWER`), `apology_two_slots` odmítnuta (`NO_SLOTS`) |
 * | „mluvím jen já“ | zákazníkovi nic (`TemplateGuards::SILENT`), otázka řemeslníkovi s oběma časy z `alternative_slots` |
 * | omluva k témuž termínu už odešla, nebo ji možná dostal a stáhl se až nový pokus (`retries_unknown`) | druhá odmítnuta (`ALREADY`) |
 * | stažená žádost, odmítnutí, uvolnění řemeslníkem, nepotvrzení zákazníkem, žádost o přesun, začatý a domluvený termín | odmítnuto (`NOT_RELEASED`) |
 * | `alternative_slots` nad termínem jiného zákazníka | chyba, žádné časy |
 *
 * TODO(#232): eval případy omluvy (vypršelé podržení po slibu, prohraná srážka, bez časů, „mluvím jen já“).
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    GrantedAreas::install(granted: true, onlyType: AppointmentsArea::class);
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

/** Otázka řemeslníkovi z myšlení pro fake model. */
function apologyQuestion(string $question): Reply
{
    return Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => $question], id: 'call_ask');
}

/**
 * Texty otázek, které řemeslníkovi založilo myšlení.
 *
 * @return list<mixed>
 */
function thoughtQuestions(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => Proposal::query()->whereNotNull('turn_id')->where('type', 'question')->pluck('payload')->map(fn (array $payload) => $payload['text'] ?? null)->all());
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
        ->body->toEndWith('Omlouvám se, termín ve čtvrtek 12. listopadu v 8:00 nakonec nevyjde. Můžu vám nabídnout jiný čas: ve středu 11. listopadu v 8:00, nebo v pátek 13. listopadu v 8:00. Napište mi, který se vám hodí.')
        ->and(Outbound::zulu($queued[0]->valid_until))->toBe('2026-11-11 07:00')
        ->and(AppointmentMessageKey::releasedOf((string) $queued[0]->idempotency_key))->toBe(Str::lower($id))
        ->and(array_map(fn (RoomMessage $message) => $message->template, Outbound::outgoing($scene->company, WatcherThoughts::room($scene))))->toBe([StillConfirmingTemplate::NAME, ApologyTwoSlotsTemplate::NAME]);
});

it('adresa termínu z ref pozorování: alternative_slots i omluva ji vezmou, špatný tvar dostane pravdivou chybu (živé ověření #1349)', function () {
    $scene = Appointments::scene();
    $id = expiredHold($scene);
    $ref = (new RecordAddress(AppointmentChanges::REF_KIND, $id))->toString();
    BlindFake::knows($scene->customerId, 'test chyby: adresa člověka místo termínu, kterou fake posílá schválně; nástroj ji má odmítnout tvarem');

    $model = apologyThought(
        $scene,
        Reply::withToolCall(AlternativeSlotsTool::NAME, ['appointment' => 'termín ve čtvrtek'], id: 'call_bad'),
        apologyCall(ApologyTwoSlotsTemplate::NAME, 'ctvrtek-8', 'call_bad_claim'),
        Reply::withToolCall(AlternativeSlotsTool::NAME, ['appointment' => "people/{$scene->customerId}"], id: 'call_person'),
        apologyCall(ApologyTwoSlotsTemplate::NAME, "people/{$scene->customerId}", 'call_person_claim'),
        Reply::withToolCall(AlternativeSlotsTool::NAME, ['appointment' => $ref], id: 'call_slots'),
        apologyCall(ApologyTwoSlotsTemplate::NAME, $ref),
    );
    $results = ReplyTurns::results($model);
    $queued = apologies($scene);

    expect($ref)->toStartWith('appointments/')
        ->and($results[0][0])->toContain(sprintf(AlternativeSlotsTool::MALFORMED, 'termín ve čtvrtek'))
        ->and($results[1][0])->toContain(sprintf(SendCustomerTemplateTool::CLAIMS, ApologyTwoSlotsTemplate::NAME, 'appointment'))
        // Adresa jiného druhu: nástroj termínů ji odmítne tvarem, tvrzení druh adresy nekontroluje a nabídka záznam nenajde.
        ->and($results[2][0])->toContain(sprintf(AlternativeSlotsTool::MALFORMED, "people/{$scene->customerId}"))
        ->and($results[3][0])->toContain(sprintf(ReleasedAppointment::NOT_RELEASED, Str::lower($scene->customerId)))
        ->and($results[4][0])->toContain('"starts_at":"2026-11-11T08:00:00+01:00"')
        ->and($queued)->toHaveCount(1)
        ->and(AppointmentMessageKey::releasedOf((string) $queued[0]->idempotency_key))->toBe(Str::lower($id));
});

it('podržení prohrálo srážku: zákazník, který prohrál, dostane omluvu se dvěma jinými časy', function () {
    $novak = Appointments::scene();
    $dvorak = $novak->otherCustomer();
    $kept = $novak->held($novak->assistant(), Appointments::slot('2026-11-11 09:00'));
    $later = $dvorak->held($novak->assistant(), Appointments::slot('2026-11-11 09:00'));
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();
    // Otázku srážky kód nezakládá (#352, část 4a): domluva dřívějšího podržení pozdější uvolní jako prohranou srážku.
    Appointments::ok($novak->confirm($novak->tradesman(), $kept));
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();

    apologyThought($dvorak, apologyCall(ApologyTwoSlotsTemplate::NAME, $later));
    $queued = apologies($dvorak);
    Outbound::dispatch('2026-11-09 10:01');

    expect($dvorak->load($later)->end_reason)->toBe(EndReason::LostCollision)
        ->and($queued)->toHaveCount(1)
        ->and(Outbound::message($novak->company, $queued[0]->id))
        ->status->toBe(OutboundStatus::Sent)
        ->body->toEndWith('Omlouvám se, termín ve středu 11. listopadu v 9:00 nakonec nevyjde. Můžu vám nabídnout jiný čas: v úterý 10. listopadu v 8:00, nebo ve středu 11. listopadu v 8:00. Napište mi, který se vám hodí.')
        ->and(apologies($novak))->toBe([]);
});

it('dva jiné časy kalendář nemá: Bára se zeptá řemeslníka a pošle omluvu bez časů', function () {
    $scene = Appointments::scene();
    $id = expiredHold($scene);
    $scene->calendarRow('absences', ['state' => 'active', 'during' => '[2026-11-10,2026-12-01)']);

    $model = apologyThought(
        $scene,
        Reply::withToolCall(AlternativeSlotsTool::NAME, ['appointment' => $id], id: 'call_slots'),
        apologyCall(ApologyTwoSlotsTemplate::NAME, $id),
        apologyQuestion('Zákazníkovi nevyšel čtvrtek v 8:00 a jiné volno v kalendáři nemáš. Jaký jiný čas mu nabídneš?'),
        apologyCall(ApologyNoSlotsTemplate::NAME, $id, 'call_no_slots'),
    );
    [$slots, $refused] = ReplyTurns::results($model);
    $queued = apologies($scene);
    Outbound::dispatch('2026-11-10 12:02');

    expect($slots[0])->toContain(json_encode(['source' => AlternativeSlotsTool::NAME, 'body' => ['appointment' => $id, 'slots' => [], 'hint' => AlternativeSlotsTool::FEWER]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
        ->and($refused[0])->toContain(sprintf(ApologyTwoSlotsOffer::NO_SLOTS, $id))
        ->and(thoughtQuestions($scene))->toHaveCount(1)
        ->and($queued)->toHaveCount(1)
        ->and($queued[0]->template)->toBe(ApologyNoSlotsTemplate::NAME)
        ->and(Outbound::zulu($queued[0]->valid_until))->toBe('2026-11-12 07:00')
        ->and(Outbound::message($scene->company, $queued[0]->id))
        ->status->toBe(OutboundStatus::Sent)
        ->body->toEndWith('Omlouvám se, termín ve čtvrtek 12. listopadu v 8:00 nakonec nevyjde. Řemeslník se vám ozve s jiným časem.');
});

it('omluva bez časů bez otázky řemeslníkovi neodejde: slib „ozve se vám“ by za něj nikdo nedržel', function () {
    $scene = Appointments::scene();
    $id = expiredHold($scene);

    $model = apologyThought($scene, apologyCall(ApologyNoSlotsTemplate::NAME, $id));

    expect(ReplyTurns::results($model)[0][0])->toContain(ApologyNoSlotsOffer::TRADESMAN_UNAWARE)
        ->and(apologies($scene))->toBe([]);
});

it('omluva se dvěma časy čeká na ráno a jeden čas mezitím obsadí: stáhne se, týž den odejde omluva s jinými časy a třetí už ne', function () {
    $scene = Appointments::scene();
    $id = expiredHold($scene);
    // Ve středu ráno jsou jiné časy od čtvrtka; čtvrtek 8:00 nevyšel, takže pátek a pondělí 8:00.
    Outbound::at('2026-11-11 06:30');
    apologyThought($scene, apologyCall(ApologyTwoSlotsTemplate::NAME, $id));
    $waiting = apologies($scene);
    $scene->calendarRow('busy_times', ['source' => 'said', 'during' => '[2026-11-13 08:00+01,2026-11-13 09:00+01)']);
    Outbound::dispatch('2026-11-11 09:00');

    apologyThought($scene, apologyCall(ApologyTwoSlotsTemplate::NAME, $id, 'call_again'));
    $again = array_values(array_filter(apologies($scene), fn (RoomMessage $message) => $message->id !== $waiting[0]->id));
    Outbound::dispatch('2026-11-11 09:02');
    $third = apologyThought($scene, apologyCall(ApologyTwoSlotsTemplate::NAME, $id, 'call_third'));

    expect($waiting)->toHaveCount(1)
        ->and($waiting[0]->held_until)->not->toBeNull()
        ->and($waiting[0]->claims)->toEqual([['kind' => 'alternative_times', 'slots' => [
            ['start' => '2026-11-13T08:00:00+01:00', 'end' => '2026-11-13T09:00:00+01:00'],
            ['start' => '2026-11-16T08:00:00+01:00', 'end' => '2026-11-16T09:00:00+01:00'],
        ]], ['kind' => 'slots_member', 'user_id' => $scene->workerId]])
        ->and(Outbound::message($scene->company, $waiting[0]->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('offered_slots_taken')
        // Obě omluvy téhož dne: druhá prošla pojistkou „jednou za den“ jen proto, že první stáhlo přeověření.
        ->and($again)->toHaveCount(1)
        ->and([$waiting[0]->local_date, $again[0]->local_date])->toBe(['2026-11-11', '2026-11-11'])
        ->and(Outbound::message($scene->company, $again[0]->id))
        ->status->toBe(OutboundStatus::Sent)
        ->body->toEndWith('Můžu vám nabídnout jiný čas: v pátek 13. listopadu v 9:00, nebo v pondělí 16. listopadu v 8:00. Napište mi, který se vám hodí.')
        ->and(ReplyTurns::results($third)[0][0])->toStartWith(sprintf(TemplateGuards::SAME_TODAY, ApologyTwoSlotsTemplate::NAME))
        ->and(apologies($scene))->toHaveCount(2);
});

it('obnovený tah po změně kalendáře najde omluvu pod týmž klíčem a druhou nepošle (review #1349 L2)', function () {
    $scene = Appointments::scene();
    $id = expiredHold($scene);
    // V úterý po 18:00 jsou jiné časy pátek a pondělí 8:00 (čtvrtek 8:00 nevyšel); obsazení změní první z nich.
    Outbound::at('2026-11-10 21:30');
    apologyThought($scene, apologyCall(ApologyTwoSlotsTemplate::NAME, $id));
    $queued = apologies($scene)[0];
    $scene->calendarRow('busy_times', ['source' => 'said', 'during' => '[2026-11-13 08:00+01,2026-11-13 09:00+01)']);

    // Totéž volání téhož kroku tahu, jako když se tah po pádu obnoví: klíč kroku je ten, pod kterým zpráva vznikla.
    $turn = CompanyContext::run($scene->company->id, fn () => TurnRecord::query()->latest('created_at')->firstOrFail()->turn());
    $runKey = collect(range(0, 5))->map(fn (int $seq) => TurnKey::call($turn->id, $seq, 0))
        ->first(fn (string $key) => str_starts_with((string) $queued->idempotency_key, TurnKey::template($key)));
    $call = new ToolCall('call_apology', SendCustomerTemplateTool::NAME, json_encode(['template_id' => ApologyTwoSlotsTemplate::NAME, 'claims' => [['kind' => 'appointment', 'id' => $id]]], JSON_THROW_ON_ERROR));
    $outcome = app(SendCustomerTemplateTool::class)->run($call, new ToolRun($turn, (string) $runKey, Actor::assistant($scene->company->id)));

    expect($runKey)->toBeString()
        ->and($outcome->text)->toBe(SendCustomerTemplateTool::QUEUED)
        ->and(apologies($scene))->toHaveCount(1);
});

it('jen jeden jiný čas v kalendáři: omluva se dvěma časy neodejde', function () {
    $scene = Appointments::scene();
    $id = expiredHold($scene);
    $scene->calendarRow('absences', ['state' => 'active', 'during' => '[2026-11-12,2026-12-01)']);

    $model = apologyThought($scene, Reply::withToolCall(AlternativeSlotsTool::NAME, ['appointment' => $id], id: 'call_slots'), apologyCall(ApologyTwoSlotsTemplate::NAME, $id));
    [$slots, $refused] = ReplyTurns::results($model);

    expect($slots[0])->toContain('"hint":"'.AlternativeSlotsTool::FEWER.'"')
        ->and($slots[0])->toContain('"starts_at":"2026-11-11T08:00:00+01:00"')
        ->and($refused[0])->toContain(sprintf(ApologyTwoSlotsOffer::NO_SLOTS, $id))
        ->and(apologies($scene))->toBe([]);
});

/** Zpráva s nabízenými časy čtvrtek 12. 11. 12:00 a pátek 13. 11. 8:00 a tvrzeními `$extra` v řádku, s klíčem `$key`. */
function offeringMessage(array $extra, string $key = 'turn:call'): RoomMessage
{
    $times = AlternativeTimes::in(Timezone::fromName('Europe/Prague'), Appointments::slot('2026-11-12 12:00'), Appointments::slot('2026-11-13 08:00'));

    return new RoomMessage(['idempotency_key' => $key, 'claims' => [$times->recorded(), ...$extra]]);
}

it('přeověření nabízených časů bere člena z řádku zprávy, ne z klíče: zpráva neodejde, když obsadili kterýkoli z časů', function (?string $busy, bool $keyed, bool $valid) {
    $scene = Appointments::scene();
    $id = expiredHold($scene);
    if ($busy !== null) {
        $scene->calendarRow('busy_times', ['source' => 'said', 'during' => $busy]);
    }
    $message = offeringMessage([SlotsMember::of($scene->workerId)->recorded()], $keyed ? AppointmentMessageKey::released('turn:call', $id) : 'turn:call');

    expect(CompanyContext::run($scene->company->id, fn () => app(SlotsStillFreeRecheck::class)->stillValid($message)))->toBe($valid);
})->with([
    'oba časy volné' => [null, true, true],
    'oba časy volné, klíč bez uvolněného termínu' => [null, false, true],
    'obsazený jen první' => ['[2026-11-12 12:00+01,2026-11-12 13:00+01)', true, false],
    'obsazený jen druhý' => ['[2026-11-13 08:00+01,2026-11-13 09:00+01)', true, false],
    'obsazený, klíč bez uvolněného termínu' => ['[2026-11-13 08:00+01,2026-11-13 09:00+01)', false, false],
]);

it('přeověření nabízených časů: zprávu s časy bez člena v řádku ověřit nejde a neodejde; zprávy bez časů se netýká', function () {
    $scene = Appointments::scene();
    $id = expiredHold($scene);
    $valid = fn (RoomMessage $message): bool => CompanyContext::run($scene->company->id, fn () => app(SlotsStillFreeRecheck::class)->stillValid($message));

    expect($valid(offeringMessage([], AppointmentMessageKey::released('turn:call', $id))))->toBeFalse()
        ->and($valid(offeringMessage([['kind' => SlotsMember::KIND, 'user_id' => 'někdo']])))->toBeFalse()
        ->and($valid(new RoomMessage(['idempotency_key' => AppointmentMessageKey::released('turn:call', $id), 'claims' => [SlotsMember::of($scene->workerId)->recorded()]])))->toBeTrue()
        ->and($valid(new RoomMessage(['idempotency_key' => 'turn:call', 'claims' => null])))->toBeTrue();
});

it('přeověření nabízených časů drží hranici firmy: s členem jiné firmy zpráva neodejde, v jeho firmě platí', function () {
    $scene = Appointments::scene();
    expiredHold($scene);
    $other = Appointments::scene(Companies::create('Novák instalace'), '777999888');
    $recheck = fn (Appointments $in, Appointments $member): bool => CompanyContext::run($in->company->id, fn () => app(SlotsStillFreeRecheck::class)->stillValid(offeringMessage([SlotsMember::of($member->workerId)->recorded()])));

    expect($recheck($scene, $other))->toBeFalse()
        ->and($recheck($other, $scene))->toBeFalse()
        ->and($recheck($other, $other))->toBeTrue()
        ->and($recheck($scene, $scene))->toBeTrue();
});

it('tvrzení jiných časů nese v řádku oba časy i s konci popořadě, i když přišly obráceně', function () {
    $later = Appointments::slot('2026-11-13 08:00', 120);
    $earlier = Appointments::slot('2026-11-12 12:00');

    expect(AlternativeTimes::in(Timezone::fromName('Europe/Prague'), $later, $earlier)->recorded())->toBe(['kind' => 'alternative_times', 'slots' => [
        ['start' => '2026-11-12T12:00:00+01:00', 'end' => '2026-11-12T13:00:00+01:00'],
        ['start' => '2026-11-13T08:00:00+01:00', 'end' => '2026-11-13T10:00:00+01:00'],
    ]]);
});

it('„mluvím jen já“: zákazníkovi omluva neodejde a řemeslník dostane otázku s oběma jinými časy', function () {
    $scene = Appointments::scene();
    $id = expiredHold($scene);
    Outbound::silent($scene->company, $scene->customerId);
    $question = 'Zákazníkovi nevyšel čtvrtek v 8:00. Volno máš ve středu 11. 11. v 8:00 a v pátek 13. 11. v 8:00. Který čas mu nabídneš?';

    $model = apologyThought($scene, Reply::withToolCall(AlternativeSlotsTool::NAME, ['appointment' => $id], id: 'call_slots'), apologyCall(ApologyTwoSlotsTemplate::NAME, $id), apologyQuestion($question));
    [$slots, $refused] = ReplyTurns::results($model);

    expect($slots[1])->toBeFalse()
        ->and($slots[0])->toContain(json_encode(['source' => AlternativeSlotsTool::NAME, 'body' => ['appointment' => $id, 'slots' => [
            ['starts_at' => '2026-11-11T08:00:00+01:00', 'ends_at' => '2026-11-11T09:00:00+01:00'],
            ['starts_at' => '2026-11-13T08:00:00+01:00', 'ends_at' => '2026-11-13T09:00:00+01:00'],
        ]]], JSON_UNESCAPED_SLASHES))
        ->and($refused[0])->toStartWith(TemplateGuards::SILENT)
        ->and(thoughtQuestions($scene))->toBe([$question])
        ->and(apologies($scene))->toBe([]);
});

it('omluva k témuž termínu už odešla, nebo ji zákazník možná dostal: druhá, ani bez časů, neodejde', function (array $patch) {
    $scene = Appointments::scene();
    $id = expiredHold($scene);
    apologyThought($scene, apologyCall(ApologyTwoSlotsTemplate::NAME, $id));
    Dossiers::patchMessage(apologies($scene)[0]->id, $patch);

    $model = apologyThought($scene, apologyQuestion('Jaký jiný čas zákazníkovi nabídneš?'), apologyCall(ApologyNoSlotsTemplate::NAME, $id));

    expect(ReplyTurns::results($model)[1][0])->toContain(sprintf(ReleasedAppointment::ALREADY, $id))
        ->and(array_map(fn (RoomMessage $message) => $message->template, apologies($scene)))->toBe([ApologyTwoSlotsTemplate::NAME]);
})->with(['odešla' => [['status' => 'sent']], 'stažený nový pokus' => [['status' => 'withdrawn', 'status_reason' => 'offered_slots_taken', 'retries_unknown' => true]]]);

it('termín, který nevyšel kvůli zákazníkovi, kvůli rozhodnutí strany nebo pořád platí, omluvu nedostane', function (Closure $appointment, EndReason|AppointmentState $state) {
    $scene = Appointments::scene();
    $id = $appointment($scene);
    $stored = $scene->load($id);

    $model = apologyThought($scene, apologyCall(ApologyTwoSlotsTemplate::NAME, $id));

    expect($state instanceof EndReason ? $stored->end_reason : $stored->state)->toBe($state)
        ->and(ReplyTurns::results($model)[0][0])->toContain(sprintf(ReleasedAppointment::NOT_RELEASED, $id))
        ->and(apologies($scene))->toBe([]);
})->with([
    'zákazník žádost stáhl' => [function (Appointments $scene): string {
        $id = $scene->held($scene->customer(), Appointments::slot('2026-11-12 08:00'));
        Appointments::ok($scene->cancel($scene->customer(), $id));

        return $id;
    }, EndReason::Withdrawn],
    'řemeslník žádost odmítl' => [function (Appointments $scene): string {
        $id = $scene->held($scene->customer(), Appointments::slot('2026-11-12 08:00'));
        Appointments::ok($scene->decline($scene->tradesman(), $id));

        return $id;
    }, EndReason::Declined],
    'řemeslník svou nabídku uvolnil' => [function (Appointments $scene): string {
        $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-12 08:00'));
        Appointments::ok($scene->release($scene->tradesman(), $id));

        return $id;
    }, EndReason::Released],
    'zákazník nepotvrdil ani v prodloužené lhůtě' => [function (Appointments $scene): string {
        Rules::activity($scene->company, true, 'unconfirmed_appointments');
        $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-13 08:00'));
        // Připomínka a pak otázka „Uvolnit, nebo ještě počkat?“: dva běhy časovačů.
        Outbound::at('2026-11-10 12:01');
        Appointments::timers();
        Appointments::timers();
        Appointments::ok($scene->extend($scene->tradesman(), $id));
        GrantedAreas::install(granted: true, onlyType: ReleaseAppointment::class);
        Outbound::at('2026-11-11 12:01');
        Appointments::timers();
        Appointments::timers();
        GrantedAreas::install(granted: true, onlyType: AppointmentsArea::class);

        return $id;
    }, EndReason::Unconfirmed],
    'vypršela žádost o přesun' => [function (Appointments $scene): string {
        $agreed = $scene->agreed(Appointments::slot('2026-11-13 08:00'));
        Appointments::ok($scene->propose($scene->customer(), $agreed, Appointments::slot('2026-11-12 08:00')));
        $id = (string) CompanyContext::run($scene->company->id, fn () => Appointment::pendingRescheduleOf($agreed)->value('id'));
        Outbound::at('2026-11-10 12:01');
        Appointments::timers();

        return $id;
    }, EndReason::Expired],
    'vypršelé podržení už začalo' => [function (Appointments $scene): string {
        $id = expiredHold($scene);
        Outbound::at('2026-11-12 08:30');

        return $id;
    }, EndReason::Expired],
    'termín je domluvený' => [fn (Appointments $scene): string => $scene->agreed(Appointments::slot('2026-11-12 08:00')), AppointmentState::Agreed],
]);

it('alternative_slots nad termínem jiného zákazníka žádné časy nedá', function () {
    $novak = Appointments::scene();
    $dvorak = $novak->otherCustomer();
    $foreign = $dvorak->held($dvorak->customer(), Appointments::slot('2026-11-12 08:00'));
    BlindFake::knows($foreign, 'test chyby: termín jiného zákazníka, který složka této místnosti nemá; fake ho posílá schválně');

    $model = apologyThought($novak, Reply::withToolCall(AlternativeSlotsTool::NAME, ['appointment' => $foreign], id: 'call_slots'));

    expect(ReplyTurns::results($model)[0][0])->toContain(sprintf(AlternativeSlotsTool::NOT_FOUND, $foreign));
});
