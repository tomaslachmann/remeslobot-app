<?php

use App\Domain\Actions\Actor;
use App\Domain\Notebook\Actions\AddNotebookEntry;
use App\Domain\Notebook\Actions\ChangeNotebookEntryState;
use App\Domain\Notebook\NotebookEntry;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Actions\InsertRow;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Přihrádka Zápisník (#1584, story #70 UC-3): `GET /drawer/notebook` čte volné seznamy (žádné pevné druhy, zakladatel
 * 18. 12. 2026) a `PUT /drawer/notebook/entries/{entry}/state` odškrtává ťuknutím stejnou akcí jako věta.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | ťuknutí na otevřenou (`done`) | odškrtnuta, verze o 1 víc |
 * | ťuknutí na hotovou (`open`) | zpět otevřená |
 * | věc už v cílovém stavu (odškrtnutá z telefonu) | beze změny, 200, verze stejná |
 * | věc mezitím zrušená | 422 `entry_cancelled`, zůstává zrušená |
 * | zrušit ťuknutím (`cancelled`) | 422, jen věta |
 * | věc cizí firmy | 404 |
 */

uses(CleanDatabase::class);

/** Přihrádka Zápisník, jak ji čte přihlášený řemeslník. */
function drawerNotebook(mixed $test, ?string $token = null, ?string $company = null): TestResponse
{
    return $test->withToken($token ?? $test->token)->getJson('/api/companies/'.($company ?? $test->company).'/drawer/notebook');
}

/** Ťuknutí na věc; `$key` je klíč požadavku. */
function tapNotebookEntry(mixed $test, string $entry, string $state, ?string $key = null, ?string $token = null, ?string $company = null): TestResponse
{
    return $test->withToken($token ?? $test->token)->withHeader('Idempotency-Key', $key ?? (string) Str::uuid7())
        ->putJson('/api/companies/'.($company ?? $test->company).'/drawer/notebook/entries/'.$entry.'/state', ['state' => $state]);
}

beforeEach(function () {
    ['token' => $this->token, 'company' => $this->company, 'user' => $this->user] = CompanyDetailsApi::owner($this);
    $this->firm = Companies::find($this->company);
    $this->writer = Actor::tradesman($this->company, $this->user->id);
    $this->job = Jobs::create($this->firm, People::create($this->firm, 'Jan Nováková', '+420777000001'), 'Koupelna Nováková');
    $add = fn (string $list, string $text, array $more = []): string => CompanyActions::run($this->firm, new AddNotebookEntry($list, $text, $more['quantity'] ?? null, $more['unit'] ?? null, $more['job'] ?? null, $more['origin'] ?? 'conversation'), actor: $this->writer)->data['entry_id'];
    $this->change = fn (string $id, string $state) => CompanyActions::run($this->firm, new ChangeNotebookEntryState($id, $state), actor: $this->writer);
    $this->version = fn (string $id): int => (int) CompanyContext::run($this->company, fn () => DB::table('notebook_entries')->where('id', $id)->value('version'));

    $this->silicone = $add('Nákup', 'silikon bílý', ['quantity' => 2.0, 'unit' => Unit::Piece, 'job' => $this->job, 'origin' => 'quote']);
    $this->glue = $add('Nákup', 'lepidlo');
    $this->grout = $add('Nákup', 'spárovačka');
    $this->hammer = $add('Půjčovna', 'vrtací kladivo');
    $this->mixer = $add('Vrátit', 'míchačka');
    ($this->change)($this->glue, NotebookEntry::DONE);
    ($this->change)($this->mixer, NotebookEntry::DONE);
    ($this->change)($this->grout, NotebookEntry::CANCELLED);
});

it('přihrádka: seznamy s otevřenými napřed podle jména, pak jen hotové; v seznamu otevřené a na konci hotové, zrušené nikde', function () {
    $notebook = drawerNotebook($this)->assertOk();

    ApiContract::matches($notebook, 'GET', '/companies/{company}/drawer/notebook');
    expect(array_map(fn (array $list) => [$list['name'], $list['open_count'], $list['done_count'], array_column($list['entries'], 'state')], $notebook->json('lists')))->toBe([
        ['Nákup', 1, 1, ['open', 'done']],
        ['Půjčovna', 1, 0, ['open']],
        ['Vrátit', 0, 1, ['done']],
    ])
        ->and($notebook->json('lists.0.entries.0'))->toBe([
            'entry' => "notebook/{$this->silicone}", 'text' => 'silikon bílý', 'amount' => '2 ks', 'state' => 'open', 'origin' => 'quote',
            'job' => "jobs/{$this->job}", 'job_title' => 'Koupelna Nováková', 'version' => 1,
        ])
        ->and($notebook->json('lists.0.entries.1.text'))->toBe('lepidlo');
});

it('hotových je v přihrádce nejvýš sto naposledy odškrtnutých, done_count je celkem; seznam jen s hotovými mimo výběr zůstane bez věcí', function () {
    foreach (range(1, 101) as $number) {
        CompanyActions::run($this->firm, new InsertRow('notebook_entries', [
            'id' => (string) Str::uuid7(), 'company_id' => $this->company, 'list' => 'Archiv', 'text' => "věc {$number}", 'origin' => 'conversation', 'state' => 'done', 'created_at' => '2026-01-01', 'updated_at' => '2026-01-01',
        ]));
    }

    $lists = collect(drawerNotebook($this)->assertOk()->json('lists'))->keyBy('name');

    expect($lists['Archiv']['done_count'])->toBe(101)
        ->and(count($lists['Archiv']['entries']))->toBeLessThanOrEqual(100)
        ->and(array_sum(array_map(fn (array $list) => count(array_filter($list['entries'], fn (array $entry) => $entry['state'] === 'done')), $lists->all())))->toBe(100)
        ->and($lists->keys()->all())->toContain('Archiv', 'Vrátit');
});

it('prázdná firma: žádné seznamy; cizí firma je 404 a bez tokenu 401', function () {
    $other = CompanyDetailsApi::owner($this);

    $empty = drawerNotebook($this, $other['token'], $other['company'])->assertOk();

    expect($empty->json())->toBe(['lists' => []]);
    ApiContract::matches($empty, 'GET', '/companies/{company}/drawer/notebook');
    drawerNotebook($this, company: $other['company'])->assertNotFound();
    $this->withoutToken()->getJson("/api/companies/{$this->company}/drawer/notebook")->assertUnauthorized();
});

it('dlaždice nese počet otevřených věcí ve všech seznamech, hotové a zrušené ne', function () {
    $sections = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer")->assertOk()->json('sections');

    expect(collect($sections)->firstWhere('name', 'notebook')['count'])->toBe(2);

    tapNotebookEntry($this, $this->silicone, 'done')->assertOk();
    $after = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer")->assertOk()->json('sections');

    expect(collect($after)->firstWhere('name', 'notebook')['count'])->toBe(1);
});

it('ťuknutí odškrtne a druhé ťuknutí vrátí; verze se posouvá stejnou akcí jako věta', function () {
    $done = tapNotebookEntry($this, $this->silicone, 'done')->assertOk();

    ApiContract::matches($done, 'PUT', '/companies/{company}/drawer/notebook/entries/{entry}/state');
    expect($done->json())->toMatchArray(['entry' => "notebook/{$this->silicone}", 'state' => 'done', 'version' => 2, 'amount' => '2 ks', 'job_title' => 'Koupelna Nováková']);

    $back = tapNotebookEntry($this, $this->silicone, 'open')->assertOk();

    expect($back->json('state'))->toBe('open')
        ->and($back->json('version'))->toBe(3);
    // Věta po ťuknutí pokračuje od téže verze, nic se nerozjede na dvě cesty.
    expect(($this->change)($this->silicone, NotebookEntry::DONE)->data['outcome'])->toBe(ChangeNotebookEntryState::CHANGED)
        ->and(($this->version)($this->silicone))->toBe(4);
});

it('věc, která už je v cílovém stavu (odškrtnutá z telefonu), se nemění a odpověď ji vrátí, jak je', function () {
    $again = tapNotebookEntry($this, $this->glue, 'done')->assertOk();

    expect($again->json('state'))->toBe('done')
        ->and($again->json('version'))->toBe(2)
        ->and(($this->version)($this->glue))->toBe(2);
});

it('opakování se stejným klíčem ťuknutí neprovede podruhé', function () {
    $key = (string) Str::uuid7();

    tapNotebookEntry($this, $this->silicone, 'done', $key)->assertOk();
    $replay = tapNotebookEntry($this, $this->silicone, 'done', $key)->assertOk();

    expect($replay->json('version'))->toBe(2)
        ->and(($this->version)($this->silicone))->toBe(2);
});

it('věc mezitím zrušená je odmítnutí s důvodem a zůstává zrušená; zrušit ťuknutím nejde', function () {
    $cancelled = tapNotebookEntry($this, $this->grout, 'done')->assertUnprocessable();
    $reopen = tapNotebookEntry($this, $this->grout, 'open')->assertUnprocessable();
    tapNotebookEntry($this, $this->silicone, 'cancelled')->assertUnprocessable();

    expect($cancelled->json('code'))->toBe('entry_cancelled')
        ->and($cancelled->json('message'))->toBe('Tahle věc je zrušená, odškrtnout ani vrátit ji tady nejde.')
        ->and($reopen->json('code'))->toBe('entry_cancelled')
        ->and(CompanyContext::run($this->company, fn () => DB::table('notebook_entries')->whereIn('id', [$this->grout, $this->silicone])->orderBy('text')->pluck('state')->all()))->toBe(['open', 'cancelled']);
});

it('věc cizí firmy je 404 a nic se nezmění; bez klíče a bez tokenu se neprovede', function () {
    $other = CompanyDetailsApi::owner($this);

    tapNotebookEntry($this, $this->silicone, 'done', token: $other['token'], company: $other['company'])->assertNotFound();
    $this->flushHeaders()->withToken($this->token)->putJson("/api/companies/{$this->company}/drawer/notebook/entries/{$this->silicone}/state", ['state' => 'done'])->assertUnprocessable();
    $this->withoutToken()->putJson("/api/companies/{$this->company}/drawer/notebook/entries/{$this->silicone}/state", ['state' => 'done'])->assertUnauthorized();

    expect(($this->version)($this->silicone))->toBe(1);
});

it('seznam je týž bez ohledu na velikost písmen (jako zápis): věci s „nákup“ a „Nákup“ jsou v jednom seznamu pod jménem první věci', function () {
    CompanyActions::run($this->firm, new InsertRow('notebook_entries', [
        'id' => (string) Str::uuid7(), 'company_id' => $this->company, 'list' => 'nákup', 'text' => 'pěna', 'origin' => 'conversation', 'state' => 'open', 'created_at' => now(), 'updated_at' => now(),
    ]));
    CompanyActions::run($this->firm, new InsertRow('notebook_entries', [
        'id' => (string) Str::uuid7(), 'company_id' => $this->company, 'list' => 'NÁKUP', 'text' => 'páska', 'origin' => 'conversation', 'state' => 'done', 'created_at' => now(), 'updated_at' => now(),
    ]));

    $lists = drawerNotebook($this)->assertOk()->json('lists');

    expect(array_column($lists, 'name'))->toBe(['Nákup', 'Půjčovna', 'Vrátit'])
        ->and([$lists[0]['open_count'], $lists[0]['done_count']])->toBe([2, 2])
        ->and(array_column($lists[0]['entries'], 'text'))->toBe(['silikon bílý', 'pěna', 'páska', 'lepidlo']);
});

it('otevřené věci jdou od nejstarší, i když byly zapsány později', function () {
    CompanyActions::run($this->firm, new InsertRow('notebook_entries', [
        'id' => (string) Str::uuid7(), 'company_id' => $this->company, 'list' => 'Nákup', 'text' => 'hřebíky', 'origin' => 'conversation', 'state' => 'open', 'created_at' => '2020-01-01', 'updated_at' => '2020-01-01',
    ]));

    expect(array_column(drawerNotebook($this)->assertOk()->json('lists.0.entries'), 'text'))->toBe(['hřebíky', 'silikon bílý', 'lepidlo']);
});

it('vrátit hotovou věc, když už je v seznamu stejná otevřená, je odmítnutí already_open a věc zůstává hotová', function () {
    CompanyActions::run($this->firm, new AddNotebookEntry('Nákup', 'lepidlo', null, null, null, 'conversation'), actor: $this->writer);

    $reopen = tapNotebookEntry($this, $this->glue, 'open')->assertUnprocessable();

    expect($reopen->json('code'))->toBe('already_open')
        ->and(CompanyContext::run($this->company, fn () => DB::table('notebook_entries')->where('id', $this->glue)->value('state')))->toBe('done');
});
