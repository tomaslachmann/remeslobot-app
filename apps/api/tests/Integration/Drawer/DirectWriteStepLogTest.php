<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\StepLog\DirectWrites\DirectWriteSteps;
use App\Domain\Assistant\Tools\CancelCalendarEntry\CancelCalendarEntryTool;
use App\Domain\Assistant\Tools\CancelCost\CancelCostTool;
use App\Domain\Assistant\Tools\CancelMistakenAppointment\CancelMistakenAppointmentTool;
use App\Domain\Assistant\Tools\ChangeJobStatus\ChangeJobStatusTool;
use App\Domain\Assistant\Tools\ChangeJobStatus\Watcher\ChangeJobStatusOnAnswerTool;
use App\Domain\Assistant\Tools\ClarifyCost\ClarifyCostTool;
use App\Domain\Assistant\Tools\CreateJob\CreateJobTool;
use App\Domain\Assistant\Tools\DiscardDraft\DiscardDraftTool;
use App\Domain\Assistant\Tools\HoldAppointment\HoldAppointmentTool;
use App\Domain\Assistant\Tools\Notebook\NotebookTool;
use App\Domain\Assistant\Tools\ReadReceipt\ReadReceiptTool;
use App\Domain\Assistant\Tools\RecordAbsence\RecordAbsenceTool;
use App\Domain\Assistant\Tools\RecordAgreedAppointment\RecordAgreedAppointmentTool;
use App\Domain\Assistant\Tools\RecordAgreedReschedule\RecordAgreedRescheduleTool;
use App\Domain\Assistant\Tools\RecordBusyTime\RecordBusyTimeTool;
use App\Domain\Assistant\Tools\RecordCost\RecordCostTool;
use App\Domain\Assistant\Tools\RecordPerson\RecordPersonTool;
use App\Domain\Assistant\Tools\RevokeAccess\RevokeAccessTool;
use App\Domain\Assistant\Tools\UpdateJob\UpdateJobTool;
use App\Domain\Assistant\Tools\UpdateJobContact\UpdateJobContactTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Calendar\Entries\CalendarEntryKind;
use App\Domain\Notebook\NotebookEntry;
use App\Domain\Steps\AssistantStep;
use App\Domain\Steps\StepChange;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Tests\Support\ApiContract;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Conversations;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\People;

/*
 * Šev 1 (#1606): přímý zápis nástroje, který prošel (obsazeno, nepřítomnost, zrušení záznamu v kalendáři), je v deníku
 * Co udělala Bára krok „udělal“ s `change` a `period` (od–do v pásmu firmy), bez důvodu. Krok jde přes sdílené rozhraní
 * `DirectWriteStep`; opakované volání, už zrušený záznam a odmítnutý zápis „udělal“ nepřidají. „Teď“ je pondělí
 * 9. 11. 2026 10:00. Tah s fake modelem jde skutečným režimem řemeslník, kroky se zapisují mimo transakci testu.
 */
uses(CleanDatabase::class);

beforeEach(function () {
    TimeTravel::to($this, '2026-11-09 10:00');
    TradesmanTurns::install();
    ['token' => $this->token, 'company' => $this->company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->firm = Companies::find($this->company);
    ['token' => $this->colleagueToken, 'user' => $colleague] = CompanyDetailsApi::owner($this);
    Companies::addMember($this->firm, $colleague, 'member');
    $this->scene = Appointments::scene($this->firm, '777123456', $user->id);
    Turns::drainEvents();

    $this->busyCall = fn (string $id = 'call_busy'): Reply => Reply::withToolCall(RecordBusyTimeTool::NAME, ['appointments_decided' => false, 'customer_named' => false, 'date' => '2026-11-13', 'all_day' => false, 'from_time' => '09:00', 'to_time' => '10:30'], id: $id);
    $this->absenceCall = fn (string $id = 'call_absence'): Reply => Reply::withToolCall(RecordAbsenceTool::NAME, ['appointments_decided' => false, 'customer_named' => false, 'first_day' => '2026-11-11', 'return_date' => '2026-11-14'], id: $id);
    $this->cancelCall = fn (string $entry, string $id = 'call_cancel'): Reply => Reply::withToolCall(CancelCalendarEntryTool::NAME, ['entry_id' => $entry], id: $id);

    $this->say = fn (array $replies, string $said = 'V pátek mám doktora.'): FakeModel => TradesmanTurns::ask($this->scene, $said, [...$replies, Reply::withText('Hotovo.')]);

    // Kroky se změnou, jak je čte řemeslník přes API, od nejnovějšího; kontrakt hlídá tvar odpovědi.
    $this->rows = function (?string $token = null): array {
        $response = $this->withToken($token ?? $this->token)->getJson("/api/companies/{$this->company}/drawer/steps")->assertOk();
        ApiContract::matches($response, 'GET', '/companies/{company}/drawer/steps');

        return array_values(array_filter($response->json('items'), fn (array $row) => isset($row['change'])));
    };
});

afterEach(fn () => Turns::repairInserts());

it('zápis obsazení je krok s od–do bez důvodu a ukazuje se v API deníku', function () {
    ($this->say)([($this->busyCall)()]);
    $rows = ($this->rows)();

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray([
            'kind' => 'did', 'command' => null, 'command_outcome' => null, 'change' => 'busy_time_recorded', 'proposal' => null, 'message' => null, 'room_id' => null,
            'period' => ['starts_at' => '2026-11-13T09:00:00+01:00', 'ends_at' => '2026-11-13T10:30:00+01:00'],
        ])
        ->and(array_keys($rows[0]))->not->toContain('customer')
        // Doktor ani jiný důvod se do kroku nedostane.
        ->and(json_encode($rows[0]))->not->toContain('doktor');
});

it('zápis nepřítomnosti je krok s dny od půlnoci prvního dne do půlnoci dne návratu', function () {
    ($this->say)([($this->absenceCall)()], 'Od středy do pátku jsem pryč.');

    expect(($this->rows)()[0])->toMatchArray([
        'kind' => 'did', 'change' => 'absence_recorded',
        'period' => ['starts_at' => '2026-11-11T00:00:00+01:00', 'ends_at' => '2026-11-14T00:00:00+01:00'],
    ]);
});

it('zrušení obsazení i nepřítomnosti je každé jeden krok se zrušeným časem', function () {
    $busy = (string) Str::uuid7();
    $absence = (string) Str::uuid7();
    $this->scene->calendarRow('busy_times', ['id' => $busy, 'source' => 'said', 'during' => '[2026-11-13 09:00+01,2026-11-13 10:30+01)']);
    $this->scene->calendarRow('absences', ['id' => $absence, 'state' => 'active', 'version' => 1, 'during' => '[2026-11-16,2026-11-19)']);
    BlindFake::knows($busy, 'záznam kalendáře z přípravy testu; výpis, ze kterého by ho Bára měla, test vynechává');
    BlindFake::knows($absence, 'záznam kalendáře z přípravy testu; výpis, ze kterého by ho Bára měla, test vynechává');

    ($this->say)([($this->cancelCall)($busy)], 'Doktor odpadl.');
    ($this->say)([($this->cancelCall)($absence)], 'Nikam nejedu.');
    $rows = ($this->rows)();

    expect(array_column($rows, 'change'))->toBe(['absence_cancelled', 'busy_time_cancelled'])
        ->and(array_column($rows, 'period'))->toBe([
            ['starts_at' => '2026-11-16T00:00:00+01:00', 'ends_at' => '2026-11-19T00:00:00+01:00'],
            ['starts_at' => '2026-11-13T09:00:00+01:00', 'ends_at' => '2026-11-13T10:30:00+01:00'],
        ]);
});

it('opakované volání téhož zápisu v jedné zprávě druhý krok nezapíše', function () {
    $model = ($this->say)([($this->busyCall)(), ($this->busyCall)('call_again')]);

    // Druhé volání je přehrání téhož příkazu (klíč z věty), ne druhý zápis.
    expect(ReplyTurns::results($model)[1][0])->toStartWith('Obsazený čas už je zapsaný')
        ->and(($this->rows)())->toHaveCount(1);
});

/** Tah, který spadne na konci (`$break`), a obnova téže věty druhým tahem; model v obou tazích zapíše totéž obsazení. */
function crashedAndRecovered(mixed $test, Closure $break): void
{
    FakeModel::swap([($test->busyCall)(), Reply::withText('Hotovo.')]);
    Conversations::append($test->scene->tradesman(), $test->scene->workerId, 'text_user', ['text' => 'V pátek mám doktora.']);
    $break();
    expect(fn () => TradesmanTurns::run($test->scene))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    FakeModel::swap([($test->busyCall)(), Reply::withText('Hotovo.')]);
    TradesmanTurns::run($test->scene);
}

it('tah, který spadl až po zápisu, obnovený druhým tahem téže věty: jedno obsazení a jeden krok', function () {
    crashedAndRecovered($this, fn () => Turns::breakTurnEnd());

    expect(($this->rows)())->toHaveCount(1)
        ->and(CompanyContext::run($this->firm->id, fn () => DB::table('busy_times')->count()))->toBe(1);
});

it('krok, který se při pádu tahu nezapsal, obnova doplní, a to jen jednou', function () {
    Exceptions::fake();
    // Krok „udělal“ se nezapíše (zápis kroku tah nezastaví) a po něm spadne krok s výsledkem volání: obnova volání přehraje.
    crashedAndRecovered($this, function () {
        Turns::breakInserts('assistant_steps', 'did');
        Turns::breakInserts('assistant_turn_steps', 'tool_result');
    });

    expect(($this->rows)())->toHaveCount(1)
        ->and(CompanyContext::run($this->firm->id, fn () => DB::table('busy_times')->count()))->toBe(1);
});

it('zrušení už zrušeného záznamu ani neznámého id krok nepřidá', function () {
    $busy = (string) Str::uuid7();
    $this->scene->calendarRow('busy_times', ['id' => $busy, 'source' => 'said', 'during' => '[2026-11-13 09:00+01,2026-11-13 10:30+01)']);
    $this->scene->calendarRow('busy_times', ['id' => $external = (string) Str::uuid7(), 'source' => 'external_calendar', 'during' => '[2026-11-12 13:00+01,2026-11-12 14:00+01)']);

    BlindFake::knows($busy, 'záznam kalendáře z přípravy testu; výpis, ze kterého by ho Bára měla, test vynechává');
    BlindFake::knows($external, 'záznam kalendáře z přípravy testu; výpis, ze kterého by ho Bára měla, test vynechává');
    BlindFake::knows($unknown = (string) Str::uuid7(), 'vymyšlené id schválně: test ověřuje, že neznámé id krok nepřidá');

    ($this->say)([($this->cancelCall)($busy)], 'Doktor odpadl.');
    ($this->say)([($this->cancelCall)($busy)], 'Doktor opravdu odpadl.');
    ($this->say)([($this->cancelCall)($external)], 'A ten z kalendáře taky.');
    ($this->say)([($this->cancelCall)($unknown)], 'A tenhle.');

    expect(array_column(($this->rows)(), 'change'))->toBe(['busy_time_cancelled']);
});

it('odmítnutý zápis je krok „zahodil“, ne „udělal“', function () {
    $past = Reply::withToolCall(RecordBusyTimeTool::NAME, ['appointments_decided' => false, 'customer_named' => false, 'date' => '2026-11-02', 'all_day' => true, 'from_time' => null, 'to_time' => null], id: 'call_past');
    ($this->say)([$past], 'Minulý týden jsem měl doktora.');
    $items = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer/steps")->assertOk()->json('items');

    expect(($this->rows)())->toBe([])
        ->and(array_column($items, 'kind'))->toBe(['discarded']);
});

it('kroky řemeslníka vidí jen on, kolega z firmy je nemá', function () {
    ($this->say)([($this->busyCall)()]);

    expect(($this->rows)())->toHaveCount(1)
        ->and(($this->rows)($this->colleagueToken))->toBe([]);
});

it('krok nese původ: tah řemeslníka a záznam příkazu zápisu', function () {
    ($this->say)([($this->busyCall)()]);

    $step = CompanyContext::run($this->firm->id, fn () => AssistantStep::query()->where('result->change', 'busy_time_recorded')->sole());
    $command = CompanyContext::run($this->firm->id, fn () => DB::table('action_invocations')->where('id', $step->action_invocation_id)->value('command_type'));

    expect($step->turn_id)->not->toBeNull()->and($command)->toBe('App\Domain\Calendar\Actions\RecordBusyTime');
});

it('zápis domluveného termínu z věty řemeslníka je krok appointment_agreed s časem termínu a příkazem zápisu (#1599)', function () {
    BlindFake::knows($this->scene->jobId, 'zakázka z přípravy testu; vyhledání, ze kterého by ji Bára měla, test vynechává');
    $call = Reply::withToolCall(RecordAgreedAppointmentTool::NAME, ['said' => 'domluveno', 'job_id' => $this->scene->jobId, 'kind' => 'survey', 'parts' => [['date' => '2026-11-11', 'from_time' => '09:00', 'to_time' => null]]], id: 'call_agreed');
    ($this->say)([$call], 'S Novákem mám domluveno zaměření ve středu v devět.');
    $rows = ($this->rows)();
    $step = CompanyContext::run($this->firm->id, fn () => AssistantStep::query()->where('result->change', 'appointment_agreed')->sole());
    $command = CompanyContext::run($this->firm->id, fn () => DB::table('action_invocations')->where('id', $step->action_invocation_id)->value('command_type'));

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['kind' => 'did', 'change' => 'appointment_agreed', 'period' => ['starts_at' => '2026-11-11T09:00:00+01:00', 'ends_at' => '2026-11-11T10:00:00+01:00']])
        ->and($command)->toBe('App\Domain\Appointments\Actions\RecordAgreedAppointment');
});

it('přesun domluvený mimo aplikaci je krok appointment_moved s novým i původním časem a příkazem přesunu (#1913, review #1929 L1)', function () {
    $agreed = $this->scene->agreed(Appointments::slot('2026-11-11 09:00'));
    Turns::drainEvents();
    BlindFake::knows($agreed, 'termín z přípravy testu; čtení dne, ze kterého by ho Bára měla, test vynechává');
    $call = Reply::withToolCall(RecordAgreedRescheduleTool::NAME, ['said' => 'přehodili na čtvrtek', 'appointment_id' => $agreed, 'parts' => [['date' => '2026-11-12', 'from_time' => '09:00', 'to_time' => null]]], id: 'call_agreed_reschedule');
    ($this->say)([$call], 'S Novákem jsme to přehodili na čtvrtek v devět.');
    $rows = ($this->rows)();
    $step = CompanyContext::run($this->firm->id, fn () => AssistantStep::query()->where('result->change', 'appointment_moved')->sole());
    $command = CompanyContext::run($this->firm->id, fn () => DB::table('action_invocations')->where('id', $step->action_invocation_id)->value('command_type'));

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['kind' => 'did', 'change' => 'appointment_moved', 'period' => ['starts_at' => '2026-11-12T09:00:00+01:00', 'ends_at' => '2026-11-12T10:00:00+01:00'], 'previous_period' => ['starts_at' => '2026-11-11T09:00:00+01:00', 'ends_at' => '2026-11-11T10:00:00+01:00']])
        ->and($command)->toBe('App\Domain\Appointments\Actions\RecordAgreedReschedule');
});

it('zakázka z věty řemeslníka je jeden krok job_created s příkazem založení; adresa a zápis vlastní krok nemají (#1573)', function () {
    BlindFake::knows($this->scene->customerId, 'zákazník z přípravy testu; vyhledání, ze kterého by ho Bára měla, test vynechává');
    $call = Reply::withToolCall(CreateJobTool::NAME, [
        'person_id' => $this->scene->customerId, 'title' => 'Koupelna', 'about' => 'Rekonstrukce koupelny.', 'open' => '', 'address' => 'Lipová 12', 'separate_job' => true,
    ], id: 'call_create_job');
    ($this->say)([$call], 'Novák chce ještě koupelnu, Lipová 12.');
    $rows = ($this->rows)();
    $step = CompanyContext::run($this->firm->id, fn () => AssistantStep::query()->where('result->change', 'job_created')->sole());
    $command = CompanyContext::run($this->firm->id, fn () => DB::table('action_invocations')->where('id', $step->action_invocation_id)->value('command_type'));

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['kind' => 'did', 'change' => 'job_created', 'message' => null, 'proposal' => null])
        ->and(json_encode($rows[0]))->not->toContain('Lipová')
        ->and($command)->toBe('App\Domain\Jobs\Actions\CreateJob');
});

it('zahozený koncept dokladu je jeden krok document_draft_discarded s příkazem smazání, bez obsahu konceptu (#1514)', function () {
    $draft = DocumentDrafts::create($this->firm, job: $this->scene->jobId);
    DocumentDrafts::addLine($this->firm, $draft);
    BlindFake::knows($draft, 'koncept z přípravy testu; Bára by ID dostala z výčtu konceptů, test ten krok vynechává');
    $call = Reply::withToolCall(DiscardDraftTool::NAME, ['document_id' => $draft, 'job_id' => null, 'name' => null, 'person_id' => null], id: 'call_discard');
    ($this->say)([$call], 'Tu fakturu zahoď.');
    $rows = ($this->rows)();
    $step = CompanyContext::run($this->firm->id, fn () => AssistantStep::query()->where('result->change', 'document_draft_discarded')->sole());
    $command = CompanyContext::run($this->firm->id, fn () => DB::table('action_invocations')->where('id', $step->action_invocation_id)->value('command_type'));

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['kind' => 'did', 'change' => 'document_draft_discarded', 'message' => null, 'proposal' => null])
        ->and($command)->toBe('App\Domain\Documents\Actions\DeleteDocumentDraft');
});

it('oprava zakázky z věty řemeslníka je krok job_renamed za přejmenování a job_site_set za adresu, bez názvu a adresy (#1575)', function () {
    BlindFake::knows($this->scene->jobId, 'zakázka scény z přípravy testu; vyhledání, ze kterého by ji Bára měla, test vynechává');
    $call = fn (array $input, string $id) => Reply::withToolCall(UpdateJobTool::NAME, ['job_id' => $this->scene->jobId, 'title' => null, 'address' => null, 'place_id' => null, ...$input], id: $id);
    ($this->say)([$call(['title' => 'Koupelna a chodba'], 'call_rename')], 'Přejmenuj to na koupelna a chodba.');
    ($this->say)([$call(['address' => 'Lipová 14'], 'call_site')], 'Adresa je Lipová 14.');
    $changes = array_column(($this->rows)(), 'change');
    $commands = CompanyContext::run($this->firm->id, fn () => AssistantStep::query()->whereIn('result->change', ['job_renamed', 'job_site_set'])->get()
        ->map(fn (AssistantStep $step) => DB::table('action_invocations')->where('id', $step->action_invocation_id)->value('command_type'))->all());

    expect($changes)->toEqualCanonicalizing(['job_renamed', 'job_site_set'])
        ->and(json_encode(($this->rows)()))->not->toContain('Lipová')->not->toContain('Koupelna')
        ->and($commands)->toEqualCanonicalizing(['App\Domain\Jobs\Actions\RenameJob', 'App\Domain\Jobs\Actions\SetJobSite']);
});

it('kontaktní osoba zakázky z věty řemeslníka je krok job_contact_added bez jména; podruhé krok nepřibude (#1567)', function () {
    $jana = People::create($this->firm, 'Jana Nováková', '603111222', []);
    BlindFake::knows($this->scene->jobId, 'zakázka scény z přípravy testu; vyhledání, ze kterého by ji Bára měla, test vynechává');
    BlindFake::knows($jana, 'člověk z přípravy testu; Bára by ho měla z record_person, test ten krok vynechává');
    $call = fn (string $id) => Reply::withToolCall(UpdateJobContactTool::NAME, ['operation' => 'add', 'job_id' => $this->scene->jobId, 'name' => null, 'person_id' => null, 'contact_person_id' => $jana], id: $id);
    ($this->say)([$call('call_contact')], 'Za Nováka u koupelny píše jeho žena Jana.');
    ($this->say)([$call('call_contact_again')], 'Jana za něj píše, jak jsem říkal.');
    $rows = ($this->rows)();
    $step = CompanyContext::run($this->firm->id, fn () => AssistantStep::query()->where('result->change', 'job_contact_added')->sole());
    $command = CompanyContext::run($this->firm->id, fn () => DB::table('action_invocations')->where('id', $step->action_invocation_id)->value('command_type'));

    expect(array_column($rows, 'change'))->toBe(['job_contact_added'])
        ->and(json_encode($rows))->not->toContain('Jana')
        ->and($command)->toBe('App\Domain\Jobs\Actions\AddJobContact');
});

it('zápisník z věty řemeslníka: zápis, odškrtnutí, vrácení a zrušení jsou kroky bez textu záznamu; změna na stejný stav a zápis téhož znovu krok nemají (#299)', function () {
    $call = fn (array $input, string $id) => Reply::withToolCall(NotebookTool::NAME, ['entry_id' => null, 'list' => 'Nákup', 'text' => null, 'quantity' => null, 'unit' => null, 'job_id' => null, 'from_quote' => false, 'state' => 'open', ...$input], id: $id);
    ($this->say)([$call(['text' => 'silikon'], 'call_add')], 'Na nákup silikon.');
    ($this->say)([$call(['text' => 'Silikon'], 'call_add_again')], 'Ještě jednou silikon.');
    $entry = CompanyContext::run($this->firm->id, fn () => NotebookEntry::query()->sole()->id);
    BlindFake::knows($entry, 'záznam z výsledku zápisu; test ten krok vynechává');
    foreach ([['done', 'Silikon mám.'], ['done', 'Silikon opravdu mám.'], ['cancelled', 'Silikon zruš.'], ['open', 'Silikon jsem si rozmyslel.']] as [$state, $said]) {
        ($this->say)([$call(['entry_id' => $entry, 'list' => null, 'state' => $state], 'call_'.md5($said))], $said);
    }
    $rows = ($this->rows)();

    expect(array_column($rows, 'change'))->toBe(['notebook_entry_reopened', 'notebook_entry_cancelled', 'notebook_entry_done', 'notebook_entry_added'])
        ->and(json_encode($rows))->not->toContain('silikon')->not->toContain('Nákup');
});

it('registr kroků pokrývá nástroje zápisu a každý druh záznamu kalendáře má krok zrušení', function () {
    expect(app(DirectWriteSteps::class)->names())->toEqualCanonicalizing([RecordBusyTimeTool::NAME, RecordAbsenceTool::NAME, CancelCalendarEntryTool::NAME, RecordAgreedAppointmentTool::NAME, HoldAppointmentTool::NAME, CancelMistakenAppointmentTool::NAME, RecordAgreedRescheduleTool::NAME, RecordPersonTool::NAME, CreateJobTool::NAME, ChangeJobStatusTool::NAME, ChangeJobStatusOnAnswerTool::NAME, DiscardDraftTool::NAME, UpdateJobTool::NAME, UpdateJobContactTool::NAME, RecordCostTool::NAME, ReadReceiptTool::NAME, ClarifyCostTool::NAME, CancelCostTool::NAME, NotebookTool::NAME, RevokeAccessTool::NAME]);

    foreach (app()->tagged(CalendarEntryKind::TAG) as $kind) {
        expect(StepChange::tryFrom("{$kind->name()}_cancelled"))->not->toBeNull();
    }
});
