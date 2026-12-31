<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Notebook\Actions\AddNotebookEntry;
use App\Domain\Notebook\Actions\ChangeNotebookEntryState;
use App\Domain\Notebook\NotebookEntry;
use App\Domain\Notebook\Reminders\Recurrence;
use App\Domain\Notebook\Reminders\SendReminders;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Informing\AlwaysAlert;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\Notebook\NotebookEntrySubject;
use App\Domain\Proposals\Types\Notice\NoticeOnce;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;

/*
 * Připomínky Zápisníku (#300): čas a opakování jsou vlastnost záznamu v libovolném seznamu, ne zvláštní druh.
 * Tabulka chování z ticketu řádek po řádku: „v pátek v 7“ přijde v pátek v 7:00, „každého 5.“ se po odeslání
 * posune na další výskyt, 31. v únoru je poslední den měsíce, zrušení po odeslání ruší jen další výskyty.
 * V čas posílá kód oznámení řemeslníkovi bez volání modelu.
 */

uses(CleanDatabase::class);

const PRAGUE = 'Europe/Prague';

beforeEach(function () {
    $this->travelTo('2026-12-14 09:00:00');
    $this->company = Companies::create('Hájek podlahy');
    $user = Companies::user();
    Companies::addMember($this->company, $user);
    $this->actor = Actor::tradesman($this->company->id, $user->id);
    $this->at = fn (string $local): CarbonImmutable => CarbonImmutable::parse($local, PRAGUE);
    $this->add = fn (string $text, ?string $remindAt, ?string $repeat = null, array $more = []): Result => CompanyActions::run($this->company, new AddNotebookEntry(
        $more['list'] ?? 'Připomínky', $text, null, null, null, 'conversation', $remindAt === null ? null : ($this->at)($remindAt), $repeat, $more['every'] ?? 1, $more['day'] ?? null,
    ), actor: $this->actor);
    $this->entry = fn (string $id): NotebookEntry => CompanyContext::run($this->company->id, fn () => NotebookEntry::query()->findOrFail($id));
    $this->notices = fn (): array => CompanyContext::run($this->company->id, fn () => Proposal::query()->where('subject_type', 'notebook_entry')->orderBy('created_at')->get()
        ->map(fn (Proposal $proposal) => [$proposal->type, $proposal->subject_id, $proposal->payload['text']])->all());
    $this->tick = function (string $now): void {
        $this->travelTo(CarbonImmutable::parse($now, PRAGUE));
        Artisan::call('notebook:reminders');
    };
});

it('„v pátek v 7 lepidlo“: připomínka je u záznamu v seznamu, který Bára pojmenovala, a Bára ji vidí ve čtení', function () {
    $id = ($this->add)('lepidlo', '2026-12-18 07:00')->data['entry_id'];
    $entry = ($this->entry)($id);

    expect($entry->remind_at?->toIso8601String())->toBe('2026-12-18T06:00:00+00:00')
        ->and($entry->recurrence)->toBeNull()
        ->and(CompanyContext::run($this->company->id, fn () => ($this->entry)($id)->described()))
        ->toMatchArray(['list' => 'Připomínky', 'text' => 'lepidlo', 'remind_at' => '2026-12-18T07:00:00+01:00'])
        ->and(CompanyContext::run($this->company->id, fn () => array_key_exists('repeat', ($this->entry)($id)->described())))->toBeFalse();
});

it('čas v minulosti odmítne; opakování bez času odmítne; neznámá četnost odmítne', function () {
    $past = ($this->add)('lepidlo', '2026-12-14 09:00');
    $noTime = ($this->add)('lepidlo', null, 'daily');
    $unknown = ($this->add)('lepidlo', '2026-12-18 07:00', 'hourly');
    $day = ($this->add)('lepidlo', '2026-12-18 07:00', 'weekly', ['day' => 5]);

    expect([$past->ok(), $past->data['code']])->toBe([false, 'reminder_in_past'])
        ->and($noTime->data['code'])->toBe('repeat_without_time')
        ->and($unknown->data['code'])->toBe('invalid_repeat')
        ->and($day->data['code'])->toBe('invalid_repeat_day')
        ->and(CompanyActions::count($this->company, 'notebook_entries'))->toBe(0);
});

it('v čas přijde oznámení řemeslníkovi s textem záznamu, jednorázová pak nic nepřipomíná; podruhé nic', function () {
    $id = ($this->add)('lepidlo', '2026-12-18 07:00')->data['entry_id'];

    ($this->tick)('2026-12-18 06:59');
    expect(($this->notices)())->toBe([]);

    ($this->tick)('2026-12-18 07:00');
    ($this->tick)('2026-12-18 07:01');

    expect(($this->notices)())->toBe([['notice', $id, 'Připomínka: lepidlo']])
        ->and(($this->entry)($id)->remind_at)->toBeNull()
        ->and(($this->entry)($id)->state)->toBe('open');
});

it('„každého 5.“: po odeslání se posune na další výskyt téhož dne a času', function () {
    $id = ($this->add)('záloha na DPH', '2027-01-05 08:00', 'monthly')->data['entry_id'];

    ($this->tick)('2027-01-05 08:00');
    $afterFirst = ($this->entry)($id)->remind_at?->setTimezone(PRAGUE)->format('Y-m-d H:i');
    ($this->tick)('2027-02-05 08:00');
    $afterSecond = ($this->entry)($id)->remind_at?->setTimezone(PRAGUE)->format('Y-m-d H:i');

    expect($afterFirst)->toBe('2027-02-05 08:00')
        ->and($afterSecond)->toBe('2027-03-05 08:00')
        ->and(count(($this->notices)()))->toBe(2);
});

it('31. v únoru je poslední den měsíce a v březnu je zase 31.; plánovač, který stál, pošle zmeškané výskyty jednou', function () {
    $id = ($this->add)('výkaz', '2027-01-31 09:00', 'monthly')->data['entry_id'];

    ($this->tick)('2027-01-31 09:00');
    $february = ($this->entry)($id)->remind_at?->setTimezone(PRAGUE)->format('Y-m-d');
    ($this->tick)('2027-02-28 09:00');
    $march = ($this->entry)($id)->remind_at?->setTimezone(PRAGUE)->format('Y-m-d');
    ($this->tick)('2027-06-01 12:00');
    $afterOutage = ($this->entry)($id)->remind_at?->setTimezone(PRAGUE)->format('Y-m-d');

    expect([$february, $march, $afterOutage])->toBe(['2027-02-28', '2027-03-31', '2027-06-30'])
        ->and(count(($this->notices)()))->toBe(3);
});

it('zrušení po odeslání ruší jen další výskyty: nic dalšího nepřijde a čas s pravidlem zmizí', function () {
    $id = ($this->add)('výkaz', '2026-12-15 08:00', 'weekly')->data['entry_id'];
    ($this->tick)('2026-12-15 08:00');

    $cancel = CompanyActions::run($this->company, new ChangeNotebookEntryState($id, 'cancelled'), actor: $this->actor);
    ($this->tick)('2026-12-22 08:00');

    expect($cancel->ok())->toBeTrue()
        ->and(count(($this->notices)()))->toBe(1)
        ->and(($this->entry)($id)->remind_at)->toBeNull()
        ->and(($this->entry)($id)->recurrence)->toBeNull()
        ->and(($this->entry)($id)->state)->toBe('cancelled');
});

it('odškrtnutý záznam před časem nic nepošle; databáze nepustí čas u záznamu, který není otevřený', function () {
    $id = ($this->add)('lepidlo', '2026-12-18 07:00')->data['entry_id'];
    CompanyActions::run($this->company, new ChangeNotebookEntryState($id, 'done'), actor: $this->actor);
    ($this->tick)('2026-12-18 07:00');

    $insert = fn () => CompanyContext::run($this->company->id, fn () => DB::table('notebook_entries')->where('id', $id)->update(['remind_at' => now()]));

    expect(($this->notices)())->toBe([])
        ->and($insert)->toThrow(QueryException::class);
});

it('opakování ve firmě s pásmem drží čas dne přes změnu času a jarní den bez půlnoci', function () {
    $zone = Timezone::fromName(PRAGUE);
    $daily = Recurrence::start('daily', 1, null, ($this->at)('2027-03-26 09:00'), $zone);
    $weekly = Recurrence::start('weekly', 2, null, ($this->at)('2027-03-23 09:00'), $zone);
    $yearly = Recurrence::start('yearly', 1, null, ($this->at)('2028-02-29 10:30'), $zone);
    $local = fn (CarbonImmutable $instant): string => $instant->setTimezone(PRAGUE)->format('Y-m-d H:i');
    $now = ($this->at)('2027-03-01 00:00');

    expect($local($daily->after(($this->at)('2027-03-27 09:00'), $now, $zone)))->toBe('2027-03-28 09:00')
        ->and($local($daily->after(($this->at)('2027-03-28 09:00'), $now, $zone)))->toBe('2027-03-29 09:00')
        ->and($local($weekly->after(($this->at)('2027-03-23 09:00'), $now, $zone)))->toBe('2027-04-06 09:00')
        ->and($local($yearly->after(($this->at)('2028-02-29 10:30'), $now, $zone)))->toBe('2029-02-28 10:30')
        ->and($local($yearly->after(($this->at)('2031-02-28 10:30'), $now, $zone)))->toBe('2032-02-29 10:30');
});

it('tatáž otevřená věc s jiným časem: čas i opakování se přepíšou na nové a výsledek nese, co bylo', function () {
    $first = ($this->add)('lepidlo', '2026-12-18 07:00', 'weekly');
    $same = ($this->add)('lepidlo', '2026-12-18 07:00', 'weekly');
    $other = ($this->add)('lepidlo', '2026-12-19 08:30', 'monthly');
    $none = ($this->add)('lepidlo', null);
    $entry = ($this->entry)($first->data['entry_id']);

    expect([$same->data['reminder_changed'], $other->data['reminder_changed'], $none->data['reminder_changed']])->toBe([false, true, false])
        ->and($other->data['entry_id'])->toBe($first->data['entry_id'])
        ->and($other->data['previous_reminder'])->toMatchArray(['remind_at' => '2026-12-18T07:00:00+01:00', 'repeat' => ['unit' => 'weekly', 'every' => 1, 'day' => null, 'time' => '07:00']])
        ->and($entry->remind_at?->toIso8601String())->toBe('2026-12-19T07:30:00+00:00')
        ->and($entry->recurrence)->toMatchArray(['unit' => 'monthly', 'day' => 19, 'time' => '08:30'])
        ->and($entry->version)->toBe(2)
        ->and(CompanyActions::count($this->company, 'notebook_entries'))->toBe(1);
});

it('nový čas bez opakování zruší dosavadní opakování; věta bez času připomínku záznamu nemění', function () {
    $id = ($this->add)('lepidlo', '2026-12-18 07:00', 'weekly')->data['entry_id'];

    ($this->add)('lepidlo', '2026-12-20 09:00');
    $afterOnce = ($this->entry)($id);
    ($this->add)('lepidlo', null);

    expect($afterOnce->recurrence)->toBeNull()
        ->and(($this->entry)($id)->remind_at?->toIso8601String())->toBe('2026-12-20T08:00:00+00:00');
});

it('jednorázová připomínka po odeslání nechá záznam otevřený bez času; tatáž věta s novým časem mu čas vrátí, a ne „původní čas zůstal“', function () {
    $id = ($this->add)('lepidlo', '2026-12-18 07:00')->data['entry_id'];
    ($this->tick)('2026-12-18 07:00');

    $again = ($this->add)('lepidlo', '2026-12-25 07:00');

    expect($again->data)->toMatchArray(['entry_id' => $id, 'reminder_changed' => true, 'previous_reminder' => ['remind_at' => null, 'repeat' => null]])
        ->and(($this->entry)($id)->remind_at?->toIso8601String())->toBe('2026-12-25T06:00:00+00:00');

    ($this->tick)('2026-12-25 07:00');
    expect(count(($this->notices)()))->toBe(2);
});

it('čas připomínky víc než pět let dopředu odmítne, těsně pod mezí projde', function () {
    $far = ($this->add)('lepidlo', '2031-12-15 09:00');
    $near = ($this->add)('lepidlo', '2031-12-13 09:00');

    expect([$far->ok(), $far->data['code']])->toBe([false, 'reminder_too_far'])
        ->and($near->ok())->toBeTrue();
});

it('krok opakování mimo 1 až 100 a den u denního a týdenního opakování odmítne', function () {
    $zero = ($this->add)('lepidlo', '2026-12-18 07:00', 'daily', ['every' => 0]);
    $many = ($this->add)('lepidlo', '2026-12-18 07:00', 'daily', ['every' => 101]);
    $daily = ($this->add)('lepidlo', '2026-12-18 07:00', 'daily', ['day' => 3]);

    expect([$zero->data['code'], $many->data['code'], $daily->data['code']])->toBe(['invalid_repeat', 'invalid_repeat', 'invalid_repeat_day'])
        ->and(CompanyActions::count($this->company, 'notebook_entries'))->toBe(0);
});

it('týdenní každý druhý týden a čtvrtletní měsíční opakování počítají krok z místního kalendáře', function () {
    $zone = Timezone::fromName(PRAGUE);
    $weekly = Recurrence::start('weekly', 2, null, ($this->at)('2026-12-18 07:00'), $zone);
    $quarterly = Recurrence::start('monthly', 3, null, ($this->at)('2026-11-30 07:00'), $zone);
    $local = fn (CarbonImmutable $instant): string => $instant->setTimezone(PRAGUE)->format('Y-m-d H:i');
    $now = ($this->at)('2026-12-14 09:00');

    expect($local($weekly->after(($this->at)('2026-12-18 07:00'), $now, $zone)))->toBe('2027-01-01 07:00')
        ->and($local($quarterly->after(($this->at)('2026-11-30 07:00'), $now, $zone)))->toBe('2027-02-28 07:00')
        ->and($local($quarterly->after(($this->at)('2027-02-28 07:00'), $now, $zone)))->toBe('2027-05-30 07:00');
});

it('pravidlo opakování z poškozených dat se nepřečte (četnost mimo výčet, krok mimo meze, chybí čas dne)', function () {
    expect(Recurrence::fromArray(['unit' => 'hourly', 'every' => 1, 'day' => null, 'time' => '07:00']))->toBeNull()
        ->and(Recurrence::fromArray(['unit' => 'daily', 'every' => 0, 'day' => null, 'time' => '07:00']))->toBeNull()
        ->and(Recurrence::fromArray(['unit' => 'daily', 'every' => 1]))->toBeNull()
        ->and(Recurrence::fromArray(['unit' => 'weekly', 'every' => 2, 'day' => null, 'time' => '07:00']))->toBeInstanceOf(Recurrence::class);
});

it('nečitelné pravidlo opakování v datech: nic se neodešle (zaloguje se) a čas se jednou vymaže, žádné tiché denní oznámení', function () {
    Log::spy();
    $id = ($this->add)('lepidlo', '2026-12-18 07:00', 'weekly')->data['entry_id'];
    CompanyActions::run($this->company, new RunStatement('update notebook_entries set recurrence = ?::jsonb where id = ?', [json_encode(['unit' => 'hourly', 'every' => 1, 'day' => null, 'time' => '07:00']), $id]));

    ($this->tick)('2026-12-18 07:00');
    ($this->tick)('2026-12-19 07:00');

    Log::shouldHaveReceived('warning')->once();
    expect(($this->notices)())->toBe([])
        ->and(($this->entry)($id)->remind_at)->toBeNull()
        ->and(($this->entry)($id)->recurrence)->toBeNull();
});

it('záznam zrušený mezi výběrem splatných a oznámením oznámení nedostane', function () {
    $id = ($this->add)('lepidlo', '2026-12-18 07:00')->data['entry_id'];
    CompanyActions::run($this->company, new ChangeNotebookEntryState($id, 'cancelled'), actor: $this->actor);

    $text = new ReflectionMethod(SendReminders::class, 'text');

    expect($text->invoke(app(SendReminders::class), $this->company->id, $id))->toBeNull();
});

it('připomínka firmy A neoznámí nic firmě B', function () {
    $other = Companies::create('Novák střechy');
    $otherUser = Companies::user();
    Companies::addMember($other, $otherUser);
    CompanyActions::run($other, new AddNotebookEntry('Připomínky', 'tmel', null, null, null, 'conversation', ($this->at)('2026-12-19 07:00'), null, 1, null), actor: Actor::tradesman($other->id, $otherUser->id));
    $id = ($this->add)('lepidlo', '2026-12-18 07:00')->data['entry_id'];
    $inOther = fn (): int => CompanyContext::run($other->id, fn () => Proposal::query()->where('subject_type', 'notebook_entry')->count());

    ($this->tick)('2026-12-18 07:00');

    expect(($this->notices)())->toBe([['notice', $id, 'Připomínka: lepidlo']])
        ->and($inOther())->toBe(0);
});

it('pád mezi oznámením a posunem času: druhý běh oznámení nezdvojí a čas jen posune', function () {
    $id = ($this->add)('lepidlo', '2026-12-18 07:00', 'daily')->data['entry_id'];
    $due = ($this->at)('2026-12-18 07:00');
    app(NoticeOnce::class)->raise($this->company->id, NotebookEntrySubject::NAME, $id, "notebook:{$id}:reminder:{$due->getTimestamp()}", About::always(AlwaysAlert::AskedFor), fn () => 'Připomínka: lepidlo');

    ($this->tick)('2026-12-18 07:00');
    ($this->tick)('2026-12-18 07:00');

    expect(($this->notices)())->toBe([['notice', $id, 'Připomínka: lepidlo']])
        ->and(($this->entry)($id)->remind_at?->setTimezone(PRAGUE)->format('Y-m-d H:i'))->toBe('2026-12-19 07:00');
});

it('vrácení zrušeného záznamu s připomínkou do open připomínku neobnoví: bez času i opakování', function () {
    $id = ($this->add)('lepidlo', '2026-12-18 07:00', 'weekly')->data['entry_id'];
    CompanyActions::run($this->company, new ChangeNotebookEntryState($id, 'cancelled'), actor: $this->actor);
    $reopen = CompanyActions::run($this->company, new ChangeNotebookEntryState($id, 'open'), actor: $this->actor);

    expect($reopen->data['state'])->toBe('open')
        ->and(($this->entry)($id)->remind_at)->toBeNull()
        ->and(($this->entry)($id)->recurrence)->toBeNull();
});

it('připomínka je vlastnost záznamu: stejný seznam může mít záznamy s časem i bez a seznam Nákup připomínku také unese', function () {
    ($this->add)('silikon', null, null, ['list' => 'Nákup']);
    $id = ($this->add)('tmel', '2026-12-17 08:00', null, ['list' => 'nákup'])->data['entry_id'];

    expect(CompanyContext::run($this->company->id, fn () => NotebookEntry::query()->orderBy('text')->pluck('list')->all()))->toBe(['Nákup', 'Nákup'])
        ->and(($this->entry)($id)->remind_at)->not->toBeNull();
});
