<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\SchemaBudget;
use App\Domain\Ai\StopReason;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Tools\CancelCalendarEntry\CancelCalendarEntryTool;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Assistant\Tools\ListCalendarEntries\ListCalendarEntriesTool;
use App\Domain\Assistant\Tools\RecordBusyTime\RecordBusyTimeTool;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Calendar\Actions\CancelCalendarEntry;
use App\Domain\Rooms\Room;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Calendar\MemberCalendarRows;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Rooms;

/*
 * Zrušení a oprava obsazení a nepřítomnosti z věty (#1478). „Teď“ je pondělí 9. 11. 2026 10:00, pracovní doba Po–Pá 8–16.
 * Obsazeno je v pátek 13. 11. 9:00–10:30, nepřítomnost 16.–18. 11. (návrat ve čtvrtek 19. 11.). Obsazeno se maže
 * (v logu událostí zůstane druh a čas zrušeného záznamu), nepřítomnost se ukončí (stav `ended`).
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TimeTravel::to($this, '2026-11-09 10:00');
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    $this->busy = (string) Str::uuid7();
    $this->absence = (string) Str::uuid7();
    $this->scene->calendarRow('busy_times', ['id' => $this->busy, 'source' => 'said', 'during' => '[2026-11-13 09:00+01,2026-11-13 10:30+01)']);
    $this->scene->calendarRow('absences', ['id' => $this->absence, 'state' => 'active', 'version' => 1, 'during' => '[2026-11-16,2026-11-19)']);
    Turns::drainEvents();

    // Záznamy z přípravy testu: výpis z první zprávy tu test vynechává (s pamětí a výpisem je hlídá ToolMemoryCalendarTest).
    $this->known = fn (string ...$ids) => array_walk($ids, fn (string $id) => BlindFake::knows($id, 'záznam kalendáře z přípravy testu; výpis, ze kterého by ho Bára měla, test vynechává'));

    $this->cancelCall = fn (string $id, string $callId = 'call_cancel'): Reply => Reply::withToolCall(CancelCalendarEntryTool::NAME, ['entry_id' => $id], id: $callId);

    $this->say = fn (array $replies, string $said = 'Doktor v pátek odpadl.'): FakeModel => TradesmanTurns::ask($this->scene, $said, [...$replies, Reply::withText('Hotovo.')]);

    $this->busyRows = fn (?Appointments $scene = null): array => CompanyContext::run(($scene ?? $this->scene)->company->id, fn () => DB::table('busy_times')->pluck('id')->all());
    $this->absenceRows = fn (?Appointments $scene = null): array => CompanyContext::run(($scene ?? $this->scene)->company->id, fn () => DB::table('absences')->get(['id', 'state', 'version'])->map(fn (object $row) => (array) $row)->all());

    // Zákazník scény napíše novou zprávu a v tahu model zavolá `list_free_slots` na 13.–18. 11.; vrátí model tahu.
    $this->customerAsks = function (Appointments $scene, string $phone = '777123456'): FakeModel {
        Rooms::sms($scene->company, $phone, 'Máte příští týden čas?');
        $model = FakeModel::swap([
            Reply::withToolCall(FreeSlotsTool::NAME, ['kind' => 'survey', 'from' => '2026-11-13', 'to' => '2026-11-18'], id: 'call_slots'),
            Reply::withText('Předám to.'),
            ReplyTurns::forcedFails(),
        ]);
        $room = (string) CompanyContext::run($scene->company->id, fn () => Room::query()->where('person_id', $scene->customerId)->value('id'));
        Turns::run($scene->company, $room);

        return $model;
    };

    $this->windows = fn (FakeModel $model): array => array_map(
        fn (array $window) => substr($window['starts_at'], 5, 11).'-'.substr($window['ends_at'], 11, 5),
        json_decode(ReplyTurns::results($model)[0][0], true, flags: JSON_THROW_ON_ERROR)['body']['windows'],
    );
});

afterEach(fn () => Turns::repairInserts());

it('Bára vidí zapsané záznamy člena s id, vnější kalendář bez možnosti zrušit, ukončené a cizí ne', function () {
    $this->scene->calendarRow('busy_times', ['id' => $external = (string) Str::uuid7(), 'source' => 'external_calendar', 'during' => '[2026-11-12 13:00+01,2026-11-12 14:00+01)']);
    $this->scene->calendarRow('absences', ['id' => (string) Str::uuid7(), 'state' => 'ended', 'version' => 2, 'during' => '[2026-11-10,2026-11-12)']);
    $membership = Companies::addMember($this->scene->company, Companies::user());
    MemberCalendarRows::insert($this->scene->company, $membership, 'busy_times', ['source' => 'said', 'during' => '[2026-11-13 12:00+01,2026-11-13 13:00+01)']);

    $model = ($this->say)([Reply::withToolCall(ListCalendarEntriesTool::NAME, ['from' => '2026-11-09', 'to' => '2026-11-20'])]);

    $body = json_decode(ReplyTurns::results($model)[0][0], true, flags: JSON_THROW_ON_ERROR)['body'];
    expect($body['total'])->toBe(3)->and($body['entries'])->toBe([
        ['id' => $external, 'kind' => 'busy_time', 'starts_at' => '2026-11-12T13:00:00+01:00', 'ends_at' => '2026-11-12T14:00:00+01:00', 'cancellable' => false],
        ['id' => $this->busy, 'kind' => 'busy_time', 'starts_at' => '2026-11-13T09:00:00+01:00', 'ends_at' => '2026-11-13T10:30:00+01:00', 'cancellable' => true],
        ['id' => $this->absence, 'kind' => 'absence', 'first_day' => '2026-11-16', 'return_date' => '2026-11-19', 'cancellable' => true],
    ]);
});

it('zrušené obsazení zmizí a čas je pro zákazníka zase volný; v logu zůstane, že existovalo', function () {
    ($this->known)($this->busy);
    $before = ($this->windows)(($this->customerAsks)($this->scene));
    $model = ($this->say)([($this->cancelCall)($this->busy)]);
    $after = ($this->windows)(($this->customerAsks)($this->scene));

    expect($before)->toContain('11-13T08:00-09:00')->not->toContain('11-13T08:00-16:00')
        ->and($after)->toContain('11-13T08:00-16:00')
        ->and(($this->busyRows)())->toBe([])
        ->and(ReplyTurns::results($model)[0])->toBe(['Záznam je zrušený a ten čas už neblokuje. Řekni řemeslníkovi, co jsi zrušila, ale neslibuj, že se čas zákazníkům nabízí: blokovat ho mohou ještě jiné záznamy, pracovní doba nebo termíny. Pokud měl čas změnit, zapiš nový přes record_busy_time nebo record_absence.', false])
        ->and(CompanyActions::events($this->scene->company, 'calendar.entry_cancelled'))->toEqual([[
            'type' => 'calendar.entry_cancelled',
            'aggregate_id' => $this->busy,
            'payload' => ['membership_id' => CompanyContext::run($this->scene->company->id, fn () => DB::table('memberships')->where('user_id', $this->scene->workerId)->value('id')), 'entry_kind' => 'busy_time',
                // Čas zrušeného obsazení zůstává v logu (smazaný řádek ho už nemá), důvod se nezapisuje nikde.
                'starts_unix' => Appointments::at('2026-11-13 09:00')->getTimestamp(),
                'ends_unix' => Appointments::at('2026-11-13 10:30')->getTimestamp(),
            ],
        ]]);
});

it('zrušená nepřítomnost se ukončí a nabídka termínů se vrátí od prvního dne', function () {
    ($this->known)($this->absence);
    ($this->say)([($this->cancelCall)($this->absence)], 'Nakonec nikam nejedu.');
    $after = ($this->windows)(($this->customerAsks)($this->scene));

    expect(($this->absenceRows)())->toBe([['id' => $this->absence, 'state' => 'ended', 'version' => 2]])
        // 17. 11. je státní svátek, proto v oknech chybí.
        ->and($after)->toContain('11-16T08:00-16:00', '11-18T08:00-16:00')
        ->and(CompanyActions::events($this->scene->company, 'calendar.entry_cancelled'))->toHaveCount(1);
});

it('opakované zrušení téhož záznamu nic nezmění a nepřidá druhou událost', function () {
    ($this->known)($this->absence, $this->busy);
    $call = ($this->cancelCall)($this->absence);
    ($this->say)([new Reply([...$call->content, ...$call->content], StopReason::ToolCall, $call->usage)]);
    $again = ($this->say)([($this->cancelCall)($this->absence)], 'Ještě jednou: nikam nejedu.');
    $gone = ($this->say)([($this->cancelCall)($this->busy), ($this->cancelCall)($this->busy, 'call_again')], 'A doktor taky odpadl.');

    expect(ReplyTurns::results($again)[0][0])->toStartWith('Záznam už byl zrušený, nic se nezměnilo.')->toContain(ListCalendarEntriesTool::NAME)
        ->and(ReplyTurns::results($again)[0][1])->toBeFalse()
        ->and(($this->absenceRows)())->toBe([['id' => $this->absence, 'state' => 'ended', 'version' => 2]])
        ->and(ReplyTurns::results($gone)[1][1])->toBeFalse()
        ->and(CompanyActions::events($this->scene->company, 'calendar.entry_cancelled'))->toHaveCount(2);

    $later = ($this->say)([($this->cancelCall)($this->busy)], 'Doktor opravdu odpadl.');
    expect(ReplyTurns::results($later)[0])->toBe([CancelCalendarEntryTool::UNKNOWN, false])
        ->and(CompanyActions::events($this->scene->company, 'calendar.entry_cancelled'))->toHaveCount(2);
});

it('obsazení z vnějšího kalendáře se neruší a Bára řekne, kde ho změnit', function () {
    $this->scene->calendarRow('busy_times', ['id' => $external = (string) Str::uuid7(), 'source' => 'external_calendar', 'during' => '[2026-11-12 13:00+01,2026-11-12 14:00+01)']);
    ($this->known)($external);

    $model = ($this->say)([($this->cancelCall)($external)]);

    expect(ReplyTurns::results($model)[0])->toBe([CancelCalendarEntryTool::EXTERNAL, false])
        ->and(($this->busyRows)())->toContain($external)
        ->and(CompanyActions::events($this->scene->company, 'calendar.entry_cancelled'))->toBe([]);
});

it('cizí id, id jiného člena i jiné firmy se nezruší', function () {
    $other = Appointments::scene(phone: '602999888');
    $other->calendarRow('busy_times', ['id' => $foreign = (string) Str::uuid7(), 'source' => 'said', 'during' => '[2026-11-13 09:00+01,2026-11-13 10:30+01)']);
    $membership = Companies::addMember($this->scene->company, Companies::user());
    MemberCalendarRows::insert($this->scene->company, $membership, 'busy_times', ['id' => $colleague = (string) Str::uuid7(), 'source' => 'said', 'during' => '[2026-11-13 12:00+01,2026-11-13 13:00+01)']);

    ($this->known)($foreign, $colleague);

    $model = ($this->say)([($this->cancelCall)($foreign), ($this->cancelCall)($colleague, 'call_colleague'), ($this->cancelCall)('není-uuid', 'call_garbage')]);

    expect(array_column(ReplyTurns::results($model), 0))->each->toBe(CancelCalendarEntryTool::UNKNOWN)
        ->and(($this->busyRows)($other))->toBe([$foreign])
        ->and(($this->busyRows)())->toContain($colleague, $this->busy)
        ->and(CompanyActions::events($this->scene->company, 'calendar.entry_cancelled'))->toBe([]);
});

it('oprava času je zrušení a nový zápis přes record_busy_time', function () {
    ($this->known)($this->busy);
    ($this->say)([
        ($this->cancelCall)($this->busy),
        Reply::withToolCall(RecordBusyTimeTool::NAME, ['appointments_decided' => false, 'customer_named' => false, 'date' => '2026-11-16', 'all_day' => false, 'from_time' => '09:00', 'to_time' => '10:30'], id: 'call_new'),
    ], 'Ne v pátek, doktora mám až v pondělí.');

    $rows = CompanyContext::run($this->scene->company->id, fn () => DB::table('busy_times')->selectRaw("to_char(lower(during) at time zone 'Europe/Prague', 'YYYY-MM-DD HH24:MI') as starts")->pluck('starts')->all());
    expect($rows)->toBe(['2026-11-16 09:00'])
        ->and(($this->busyRows)())->not->toContain($this->busy);
});

it('akce odmítne cizí aktér i zákazník a nic nezruší', function (Closure $actor, string $code) {
    $result = CompanyActions::run($this->scene->company, new CancelCalendarEntry($this->scene->workerId, $this->busy), actor: $actor($this->scene));

    expect($result->rejectionCode('unknown'))->toBe($code)
        ->and(($this->busyRows)())->toContain($this->busy);
})->with([
    'jiný člen' => [fn (Appointments $scene) => Actor::tradesman($scene->company->id, (string) Str::uuid()), 'own_calendar_only'],
    'zákazník' => [fn (Appointments $scene) => $scene->customer(), 'forbidden_for_customer'],
    'systém' => [fn (Appointments $scene) => $scene->system(), 'own_calendar_only'],
]);

it('zákaznický tah nemá nástroje kalendáře řemeslníka a nevidí nic než volná okna', function () {
    $model = ($this->customerAsks)($this->scene);
    $sent = json_encode(array_map(fn (Prompt $prompt) => [$prompt->system, $prompt->messages], $model->prompts()), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $tools = array_map(fn (TurnTool $tool) => $tool->name(), app(TurnTools::class)->forMode(AssistantMode::Customer));

    expect($tools)->not->toContain(CancelCalendarEntryTool::NAME)->not->toContain(ListCalendarEntriesTool::NAME)
        ->and($sent)->not->toContain($this->busy)->not->toContain($this->absence);
});

it('strict schéma zrušení se vejde bez neodhadovaných omezení a rozpočet režimu zůstane v mezích', function () {
    $tool = app(CancelCalendarEntryTool::class)->definition();

    expect($tool->strict)->toBeTrue()
        ->and(SchemaBudget::of([$tool])->violations())->toBe([])
        ->and(app(TurnTools::class)->budget(AssistantMode::Tradesman)->violations())->toBe([]);
});

it('událost zrušené nepřítomnosti nese její čas od půlnoci prvního dne do půlnoci dne návratu', function () {
    ($this->known)($this->absence);
    ($this->say)([($this->cancelCall)($this->absence)], 'Nakonec nikam nejedu.');

    $event = CompanyActions::events($this->scene->company, 'calendar.entry_cancelled')[0];
    expect($event['aggregate_id'])->toBe($this->absence)
        ->and($event['payload'])->toMatchArray([
            'entry_kind' => 'absence',
            'starts_unix' => Appointments::at('2026-11-16 00:00')->getTimestamp(),
            'ends_unix' => Appointments::at('2026-11-19 00:00')->getTimestamp(),
        ]);
});

it('právě běžící nepřítomnost se zruší celá', function () {
    ($this->known)($this->absence);
    TimeTravel::to($this, '2026-11-17 10:00');

    ($this->say)([($this->cancelCall)($this->absence)], 'Jsem zpátky už dnes.');

    expect(($this->absenceRows)())->toBe([['id' => $this->absence, 'state' => 'ended', 'version' => 2]])
        ->and(CompanyActions::events($this->scene->company, 'calendar.entry_cancelled'))->toHaveCount(1);
});

it('po zrušení jednoho z překrývajících se obsazení Bára dostane ta, která čas dál blokují, a nic neslibuje', function () {
    $this->scene->calendarRow('busy_times', ['id' => $duplicate = (string) Str::uuid7(), 'source' => 'said', 'during' => '[2026-11-13 09:30+01,2026-11-13 11:00+01)']);
    ($this->known)($this->busy, $duplicate);

    $model = ($this->say)([($this->cancelCall)($this->busy)]);

    [$text] = ReplyTurns::results($model)[0];
    expect($text)->toContain('V tom rozsahu zůstávají tyto další záznamy')->toContain($duplicate)->not->toContain($this->busy.'"')
        ->and($text)->not->toContain('zase nabízí');
    $alone = ($this->say)([($this->cancelCall)($duplicate)], 'Doktor odpadl úplně.');
    expect(ReplyTurns::results($alone)[0][0])->not->toContain('V tom rozsahu zůstávají');
});

it('výpis záznamů má strop a řekne celkový počet', function () {
    for ($i = 0; $i < ListCalendarEntriesTool::MAX_LISTED; $i++) {
        $this->scene->calendarRow('busy_times', ['source' => 'said', 'during' => '[2026-11-12 08:00+01,2026-11-12 09:00+01)']);
    }

    $model = ($this->say)([Reply::withToolCall(ListCalendarEntriesTool::NAME, ['from' => '2026-11-09', 'to' => '2026-11-20'])]);

    $body = json_decode(ReplyTurns::results($model)[0][0], true, flags: JSON_THROW_ON_ERROR)['body'];
    expect($body['total'])->toBe(ListCalendarEntriesTool::MAX_LISTED + 2)
        ->and($body['entries'])->toHaveCount(ListCalendarEntriesTool::MAX_LISTED)
        ->and($body['note'])->toContain('prvních 50 nejbližších');
});

it('po zrušení vícedenní nepřítomnosti Bára dostane jen to, co v těch dnech zůstává, s jeho vlastním časem', function () {
    $this->scene->calendarRow('busy_times', ['id' => $inside = (string) Str::uuid7(), 'source' => 'said', 'during' => '[2026-11-18 09:00+01,2026-11-18 10:30+01)']);
    ($this->known)($this->absence);

    $model = ($this->say)([($this->cancelCall)($this->absence)], 'Nakonec nikam nejedu.');

    [$text] = ReplyTurns::results($model)[0];
    expect($text)->toContain('každý zabírá jen svůj vlastní čas (od–do), ne celý zrušený rozsah')
        ->toContain($inside)->toContain('2026-11-18T09:00:00+01:00')->toContain('2026-11-18T10:30:00+01:00')
        ->not->toContain('dál blokují');
});

it('ořez výpisu podle stropu jde podle času, ne podle druhu záznamu', function () {
    // Nepřítomnost 16.–18. 11. je časově před 50 obsazeními z 20. 11., takže se musí vejít do výpisu; obsazení téhož dne
    // 16. 11. v 9:00 je až za ní (nepřítomnost začíná o půlnoci), i když se datum a čas zapisují různě.
    $this->scene->calendarRow('busy_times', ['id' => $sameDay = (string) Str::uuid7(), 'source' => 'said', 'during' => '[2026-11-16 09:00+01,2026-11-16 10:00+01)']);
    for ($i = 0; $i < ListCalendarEntriesTool::MAX_LISTED; $i++) {
        $this->scene->calendarRow('busy_times', ['source' => 'said', 'during' => '[2026-11-20 08:00+01,2026-11-20 09:00+01)']);
    }

    $model = ($this->say)([Reply::withToolCall(ListCalendarEntriesTool::NAME, ['from' => '2026-11-09', 'to' => '2026-11-20'])]);

    $entries = json_decode(ReplyTurns::results($model)[0][0], true, flags: JSON_THROW_ON_ERROR)['body']['entries'];
    expect($entries)->toHaveCount(ListCalendarEntriesTool::MAX_LISTED)
        ->and(array_column($entries, 'id'))->toContain($this->busy, $this->absence)
        ->and(array_slice(array_column($entries, 'id'), 0, 3))->toBe([$this->busy, $this->absence, $sameDay]);
});
