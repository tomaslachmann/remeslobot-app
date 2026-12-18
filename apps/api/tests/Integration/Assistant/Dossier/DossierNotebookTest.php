<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Assistant\Context\Dossier\OpenItems\Notebook\NotebookItems;
use App\Domain\Events\CueSubject;
use App\Domain\Notebook\Actions\AddNotebookEntry;
use App\Domain\Notebook\Actions\ChangeNotebookEntryState;
use App\Domain\Notebook\NotebookEntry;
use App\Domain\Units\Unit;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;

/*
 * Otevřené záznamy Zápisníku ve složce (#1587, story #70 UC-4): po seznamech, jak je řemeslník pojmenoval (volné seznamy,
 * žádné pevné druhy), jen fakta; kdy věc připomenout, posuzuje Bára, kód žádné pravidlo nemá.
 *
 * | Situace | Ve složce (`open_items.notebook_entries`) |
 * |---|---|
 * | otevřené záznamy ve dvou seznamech | řádek na seznam: jméno, počet otevřených, záznamy od nejstaršího se `written_at` |
 * | hotový nebo zrušený záznam | není; vrácený do open je zpět |
 * | seznam jen s hotovými záznamy | řádek chybí |
 * | seznamy se liší velikostí písmen (i Ž/Č) | jeden řádek pod jménem prvního zápisu |
 * | složka firmy | záznamy všech seznamů, i bez zakázky |
 * | složka zakázky | jen záznamy k zakázce; bez nich část chybí |
 * | složka člověka | nic |
 * | víc záznamů než limit | nejvýš limit záznamů, `open_count` říká, kolik jich je; velký starý seznam nevytlačí ostatní |
 * | žádný záznam; druhá firma | část chybí; cizí záznamy ve složce nejsou |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    test()->travelTo(Appointments::at('2026-11-05 10:00'));
    $scene = Appointments::scene();
    $this->company = $scene->company;
    $this->writer = Actor::tradesman($scene->company->id, $scene->workerId);
    $this->person = $scene->customerId;
    $this->job = $scene->jobId;
    $this->add = function (string $list, string $text, array $more = [], mixed $company = null): string {
        test()->travel(1)->minutes();

        return CompanyActions::run($company ?? $this->company, new AddNotebookEntry($list, $text, $more['quantity'] ?? null, $more['unit'] ?? null, $more['job'] ?? null, 'conversation'), actor: $more['actor'] ?? $this->writer)->data['entry_id'];
    };
    $this->change = fn (string $id, string $state) => CompanyActions::run($this->company, new ChangeNotebookEntryState($id, $state), actor: $this->writer);
    $this->notebook = fn (string $type = CueSubject::COMPANY, ?string $id = null, mixed $company = null): ?array => Dossiers::of($company ?? $this->company, $type, $id ?? ($company ?? $this->company)->id, Appointments::at('2026-11-06 09:00'))['open_items'][NotebookItems::NAME] ?? null;
});

it('složka firmy nese otevřené záznamy po seznamech od nejstaršího, s počtem a časem zápisu', function () {
    $silicone = ($this->add)('Nákup', 'silikon bílý', ['quantity' => 2.0, 'unit' => Unit::Piece, 'job' => $this->job]);
    $tool = ($this->add)('Půjčovna', 'vrtací kladivo');
    $glue = ($this->add)('Nákup', 'lepidlo');

    $lists = ($this->notebook)();

    expect($lists)->toHaveCount(2)
        ->and(array_column($lists, 'list'))->toBe(['Nákup', 'Půjčovna'])
        ->and(array_column($lists, 'open_count'))->toBe([2, 1])
        ->and(array_column($lists[0]['entries'], 'entry_id'))->toBe([$silicone, $glue])
        ->and($lists[0]['entries'][0])->toMatchArray(['text' => 'silikon bílý', 'amount' => '2 ks', 'job_id' => $this->job])
        ->and($lists[0]['entries'][0])->not->toHaveKeys(['list', 'state'])
        ->and($lists[0]['entries'][0]['written_at'])->toStartWith('2026-11-05T10:01:00')
        ->and($lists[1]['entries'][0]['entry_id'])->toBe($tool);
});

it('hotový a zrušený záznam ve složce není, vrácený do open je zpět a seznam jen s hotovými chybí', function () {
    $glue = ($this->add)('Nákup', 'lepidlo');
    $grout = ($this->add)('Nákup', 'spárovačka');
    $tool = ($this->add)('Půjčovna', 'vrtací kladivo');
    ($this->change)($glue, NotebookEntry::DONE);
    ($this->change)($grout, NotebookEntry::CANCELLED);
    ($this->change)($tool, NotebookEntry::DONE);

    expect(($this->notebook)())->toBeNull();

    ($this->change)($glue, NotebookEntry::OPEN);

    $lists = ($this->notebook)();

    expect($lists)->toHaveCount(1)
        ->and($lists[0])->toMatchArray(['list' => 'Nákup', 'open_count' => 1])
        ->and(array_column($lists[0]['entries'], 'entry_id'))->toBe([$glue]);
});

it('seznamy téhož jména jiné velikosti písmen jsou jeden řádek pod jménem prvního zápisu', function () {
    ($this->add)('Nákup', 'lepidlo');
    ($this->add)('nákup', 'silikon');

    $lists = ($this->notebook)();

    expect($lists)->toHaveCount(1)->and($lists[0]['list'])->toBe('Nákup')->and($lists[0]['open_count'])->toBe(2);
});

it('složka zakázky nese jen záznamy k ní, složka člověka nic', function () {
    $silicone = ($this->add)('Nákup', 'silikon', ['job' => $this->job]);
    ($this->add)('Nákup', 'lepidlo');

    $lists = ($this->notebook)(CueSubject::JOB, $this->job);

    expect($lists)->toHaveCount(1)
        ->and(array_column($lists[0]['entries'], 'entry_id'))->toBe([$silicone])
        ->and($lists[0]['open_count'])->toBe(1)
        ->and(($this->notebook)(CueSubject::ROOM, Dossiers::room($this->company, $this->person)))->toBeNull();
});

it('zakázka bez záznamů a firma bez záznamů část nenesou', function () {
    expect(($this->notebook)())->toBeNull()
        ->and(($this->notebook)(CueSubject::JOB, $this->job))->toBeNull();
});

it('záznamů je víc, než se vejde: ve složce je nejvýš limit a open_count říká, kolik jich je', function () {
    $limit = Dossier::PER_PART;
    foreach (range(1, $limit + 2) as $n) {
        ($this->add)('Nákup', "věc {$n}");
    }

    $lists = ($this->notebook)();

    expect($lists)->toHaveCount(1)
        ->and($lists[0]['open_count'])->toBe($limit + 2)
        ->and($lists[0]['entries'])->toHaveCount($limit)
        ->and($lists[0]['entries'][0]['text'])->toBe('věc 1');
});

it('starý velký seznam nevytlačí ostatní: každý seznam má řádek, záznamy se dělí v rámci limitu', function () {
    foreach (range(1, Dossier::PER_PART + 2) as $n) {
        ($this->add)('Nákup', "věc {$n}");
    }
    $tool = ($this->add)('Půjčovna', 'vrtací kladivo');

    $lists = ($this->notebook)();

    expect(array_column($lists, 'list'))->toBe(['Nákup', 'Půjčovna'])
        ->and(array_column($lists, 'open_count'))->toBe([Dossier::PER_PART + 2, 1])
        ->and($lists[0]['entries'])->toHaveCount(Dossier::PER_PART / 2)
        ->and(array_column($lists[1]['entries'], 'entry_id'))->toBe([$tool]);
});

it('seznamy s diakritikou ve velikosti písmen (Žňě, Čerpadla) se slévají jako jeden řádek', function () {
    ($this->add)('Žádanky', 'čerpadlo');
    ($this->add)('žádanky', 'ždímačka');
    ($this->add)('ŽÁDANKY', 'čep');

    $lists = ($this->notebook)();

    expect($lists)->toHaveCount(1)->and($lists[0]['list'])->toBe('Žádanky')->and($lists[0]['open_count'])->toBe(3);
});

it('cizí záznamy druhé firmy ve složce nejsou', function () {
    $other = Companies::create('Jiná firma');
    $user = Companies::user();
    Companies::addMember($other, $user);
    ($this->add)('Nákup', 'cizí lepidlo', ['actor' => Actor::tradesman($other->id, $user->id)], $other);

    expect(($this->notebook)())->toBeNull();
});
