<?php

use App\Domain\Actions\Actor;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\Notebook\Actions\AddNotebookEntry;
use App\Domain\Notebook\Actions\ChangeNotebookEntryState;
use App\Domain\Notebook\NotebookEntry;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Druh záznamu `notebook` (#299): záznamy Zápisníku pro čtecí nástroje šuplíku. Otevřené a hotové jsou ve výchozím výpisu,
 * zrušené jen filtrem stavu; hledá se v textu a názvu seznamu; firma B záznamy firmy A nevidí.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->company = Companies::create('Hájek podlahy');
    $owner = Companies::user();
    Companies::addMember($this->company, $owner);
    $this->writer = Actor::tradesman($this->company->id, $owner->id);
    $this->reader = Actor::assistantFor($this->company->id, $owner->id);
    $this->job = Jobs::create($this->company, People::create($this->company, 'Jan Nováková', '+420777000001'), 'Koupelna Nováková');
    $add = fn (string $list, string $text, array $more = []): string => CompanyActions::run($this->company, new AddNotebookEntry($list, $text, $more['quantity'] ?? null, $more['unit'] ?? null, $more['job'] ?? null, 'conversation'), actor: $this->writer)->data['entry_id'];
    $change = fn (string $id, string $state) => CompanyActions::run($this->company, new ChangeNotebookEntryState($id, $state), actor: $this->writer);

    $this->silicone = $add('Nákup', 'silikon bílý', ['quantity' => 2.0, 'unit' => Unit::Piece, 'job' => $this->job]);
    $this->glue = $add('Nákup', 'lepidlo');
    $this->tool = $add('Půjčovna', 'vrtací kladivo');
    $this->grout = $add('Nákup', 'spárovačka');
    $change($this->glue, NotebookEntry::DONE);
    $change($this->grout, NotebookEntry::CANCELLED);

    $this->in = fn (Closure $read) => CompanyContext::run($this->company->id, fn () => $read(app(RecordKinds::class)));
    $this->list = fn (array $filters = []): RecordPage => ($this->in)(fn (RecordKinds $kinds) => $kinds->list($kinds->query('notebook', $filters, null, 20, null), $this->reader));
    $this->search = fn (string $text, array $filters = []): RecordPage => ($this->in)(fn (RecordKinds $kinds) => $kinds->search(new TextQuery($text), $kinds->query('notebook', $filters), $this->reader));
    $this->ids = fn (RecordPage $page): array => array_map(fn (RecordRow $row) => $row->address->id, $page->items);
});

it('výpis ukazuje otevřené a hotové od nejnovějšího, zrušené ne; řádek nese stav a pod textem seznam, množství a zakázku', function () {
    $listed = ($this->list)();

    expect(($this->ids)($listed))->toBe([$this->tool, $this->glue, $this->silicone])
        ->and($listed->count)->toBe(3)
        ->and(array_map(fn (RecordRow $row) => [$row->title, $row->status], $listed->items))->toBe([['vrtací kladivo', 'open'], ['lepidlo', 'done'], ['silikon bílý', 'open']])
        ->and($listed->items[2]->subtitle)->toBe('Nákup · 2 ks · Koupelna Nováková');
});

it('filtry: seznam, stav (zrušené jen výslovně) a zakázka', function () {
    expect(($this->ids)(($this->list)(['list' => 'Nákup'])))->toBe([$this->glue, $this->silicone])
        ->and(($this->ids)(($this->list)(['state' => 'cancelled'])))->toBe([$this->grout])
        ->and(($this->ids)(($this->list)(['state' => 'open'])))->toBe([$this->tool, $this->silicone])
        ->and(($this->ids)(($this->list)(['job_id' => $this->job])))->toBe([$this->silicone]);
});

it('filtr seznamu porovnává jako zápis, bez ohledu na velikost písmen, a nic dalšího nenormalizuje', function () {
    expect(($this->ids)(($this->list)(['list' => 'nákup'])))->toBe([$this->glue, $this->silicone])
        ->and(($this->ids)(($this->list)(['list' => 'NÁKUP'])))->toBe([$this->glue, $this->silicone])
        ->and(($this->ids)(($this->list)(['list' => 'Nakup'])))->toBe([])
        ->and(($this->ids)(($this->search)('lepidlo', ['list' => 'nákup'])))->toBe([$this->glue]);
});

it('hledání najde podle textu i názvu seznamu, zrušené jen s filtrem stavu', function () {
    expect(($this->ids)(($this->search)('silikon')))->toBe([$this->silicone])
        ->and(($this->ids)(($this->search)('Půjčovna')))->toBe([$this->tool])
        ->and(($this->ids)(($this->search)('spárovačka')))->toBe([])
        ->and(($this->ids)(($this->search)('spárovačka', ['state' => 'cancelled'])))->toBe([$this->grout]);
});

it('detail nese záznam, stav, původ, množství a zakázku; neznámá adresa je prázdná', function () {
    $read = ($this->in)(fn (RecordKinds $kinds) => $kinds->read("notebook/{$this->silicone}", $this->reader));

    expect($read)->toMatchArray([
        'address' => "notebook/{$this->silicone}", 'entry_id' => $this->silicone, 'list' => 'Nákup', 'text' => 'silikon bílý', 'amount' => '2 ks',
        'state' => 'open', 'origin' => 'conversation', 'job' => "jobs/{$this->job}", 'job_title' => 'Koupelna Nováková',
    ])
        ->and(($this->in)(fn (RecordKinds $kinds) => $kinds->read('notebook/019a0000-0000-7000-8000-000000000001', $this->reader)))->toBeNull();
});

it('firma B záznamy firmy A nevidí ani v hledání, ani ve čtení', function () {
    $b = Companies::create('Novák instalace');
    $user = Companies::user();
    Companies::addMember($b, $user);
    $reader = Actor::assistantFor($b->id, $user->id);
    $in = fn (Closure $read) => CompanyContext::run($b->id, fn () => $read(app(RecordKinds::class)));

    expect($in(fn (RecordKinds $kinds) => $kinds->list($kinds->query('notebook', [], null, 20, null), $reader))->count)->toBe(0)
        ->and($in(fn (RecordKinds $kinds) => $kinds->search(new TextQuery('silikon'), $kinds->query('notebook', []), $reader))->items)->toBe([])
        ->and($in(fn (RecordKinds $kinds) => $kinds->read("notebook/{$this->silicone}", $reader)))->toBeNull();
});
