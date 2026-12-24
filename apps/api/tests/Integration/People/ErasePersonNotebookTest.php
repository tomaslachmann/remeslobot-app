<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\Notebook\Actions\AddNotebookEntry;
use App\Domain\Notebook\Actions\ChangeNotebookEntryState;
use App\Domain\Notebook\NotebookEntry;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\Proposals\Subjects\Notebook\NotebookEntrySubject;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Šev 1 (#1569): záznam Zápisníku ví, o kom je (`personIds`), a výmaz ho podle toho najde.
 *
 * | Záznam | Po výmazu člověka |
 * |---|---|
 * | bez zakázky, o vymazaném, i hotový a zrušený | smazaný i s textem ve vstupu příkazu |
 * | o někom, kdo se do vymazaného sloučil | smazaný |
 * | o vymazaném a ještě o někom | smazaný celý |
 * | o vymazaném u zakázky jiného zákazníka, nebo u zakázky, která na jiného přešla | smazaný |
 * | u zakázky přepsané na jiného: z doby vymazaného i bez vazby, a s vazbou na něj i po přepsání | smazaný |
 * | u zakázky přepsané na jiného: zapsaný po přepsání bez vazby na vymazaného | beze změny |
 * | o jiném člověku, o nikom, jiná firma | beze změny |
 * | nový záznam o vymazaném nebo k jeho zakázce, i s chybnou hodnotou | `person_erased`, text ve vstupu nezůstane |
 * | odmítnutý pokus o něm; tatáž věc zapsaná znovu jen o jiném | text ze vstupu zmizí |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    [$this->company, $this->other] = Companies::two();
    $this->actors = [];
    foreach ([$this->company, $this->other] as $company) {
        $member = Companies::user();
        Companies::addMember($company, $member);
        $this->actors[$company->id] = Actor::tradesman($company->id, (string) $member->id);
    }
    $this->run = fn (Action $action, ?Company $company = null): Result => CompanyActions::run($company ?? $this->company, $action, actor: $this->actors[($company ?? $this->company)->id]);
    $this->add = fn (string $text, array $people, ?string $job = null, ?Company $company = null): Result => ($this->run)(new AddNotebookEntry('Nápady', $text, null, null, $job, 'conversation', personIds: $people), $company);
    $this->note = function (string $text, array $people, ?string $job = null, ?Company $company = null): string {
        $result = ($this->add)($text, $people, $job, $company);
        expect($result->ok())->toBeTrue($result->reason ?? '');

        return $result->data['entry_id'];
    };
    $this->erase = function (string $person): void {
        $result = ($this->run)(new ErasePerson($person));
        expect($result->ok())->toBeTrue($result->reason ?? '');
    };
    $this->entries = fn (?Company $company = null): array => CompanyContext::run(($company ?? $this->company)->id, fn () => DB::table('notebook_entries')->pluck('id')->all());
    $this->about = fn (string $entry): array => CompanyContext::run($this->company->id, fn () => DB::table('notebook_entry_people')->where('entry_id', $entry)->pluck('person_id')->sort()->values()->all());
    $this->inputs = fn (?Company $company = null): string => CompanyContext::run(($company ?? $this->company)->id, fn () => json_encode(
        DB::table('action_invocations')->where('command_type', AddNotebookEntry::class)->pluck('input')->map(fn (string $input) => json_decode($input, true))->all(), JSON_UNESCAPED_UNICODE,
    ));

    $this->novak = People::create($this->company, 'Karel Novák', '+420777000111');
    $this->neighbour = People::create($this->company, 'Petr Soused', '+420777000222');
});

it('záznam bez zakázky o vymazaném zmizí v každém stavu i ze vstupu příkazu, ostatní zůstanou', function () {
    ($this->note)('Novák chce na jaře plot', [$this->novak]);
    foreach (['done', 'cancelled'] as $state) {
        expect(($this->run)(new ChangeNotebookEntryState(($this->note)("Novák {$state}", [$this->novak]), $state))->ok())->toBeTrue();
    }
    $kept = [($this->note)('Soused chce pergolu', [$this->neighbour]), ($this->note)('silikon', [])];
    $foreign = ($this->note)('Novák chce na jaře plot', [People::create($this->other, 'Karel Novák', '+420777000111')], null, $this->other);

    ($this->erase)($this->novak);

    expect(($this->entries)())->toEqualCanonicalizing($kept)
        ->and(($this->about)($kept[0]))->toBe([$this->neighbour])
        ->and(($this->inputs)())->not->toContain('Novák')->toContain('Soused chce pergolu')->toContain('silikon')
        ->and(($this->entries)($this->other))->toBe([$foreign])
        ->and(($this->inputs)($this->other))->toContain('Novák chce na jaře plot');
});

it('záznam o víc lidech se smaže celý, ať se vymaže kterýkoli z nich', function (string $who) {
    ($this->note)('Novák a Soused chtějí společný plot', [$this->novak, $this->neighbour]);

    ($this->erase)($this->{$who});

    expect(($this->entries)())->toBe([])
        ->and(($this->inputs)())->not->toContain('společný plot')
        ->and(CompanyActions::count($this->company, 'notebook_entry_people'))->toBe(0);
})->with(['první' => 'novak', 'druhý' => 'neighbour']);

it('sloučení převede vazbu na výsledného bez duplicit a výmaz výsledného záznam najde', function () {
    $duplicate = People::create($this->company, 'K. Novák', '+420777000333');
    $moved = ($this->note)('Novák chce vrata', [$duplicate]);
    $both = ($this->note)('Novák chce branku', [$duplicate, $this->novak]);
    $kept = ($this->note)('Soused chce pergolu', [$this->neighbour]);

    People::merge($this->company, $duplicate, $this->novak);

    expect(($this->about)($moved))->toBe([$this->novak])
        ->and(($this->about)($both))->toBe([$this->novak])
        ->and(($this->about)($kept))->toBe([$this->neighbour]);

    // Staré ID z dřívějšího výsledku vede na výsledného.
    expect(($this->about)(($this->note)('Novák chce plot', [$duplicate])))->toBe([$this->novak]);

    ($this->erase)($this->novak);

    expect(($this->entries)())->toBe([$kept])
        ->and(($this->inputs)())->not->toContain('Novák');
});

it('záznam o vymazaném zmizí i u zakázky jiného zákazníka a u zakázky, která na jiného přešla', function () {
    $neighbourJob = Jobs::create($this->company, $this->neighbour, 'Plot');
    $movedJob = Jobs::create($this->company, $this->novak, 'Vrata');
    ($this->note)('Novák půjčí míchačku', [$this->novak], $neighbourJob);
    ($this->note)('Novák chce zelená vrata', [$this->novak], $movedJob);
    $kept = ($this->note)('pletivo', [], $neighbourJob);
    $changed = ($this->run)(new ChangeJobCustomer($movedJob, $this->neighbour, Jobs::load($this->company, $movedJob)->version));
    expect($changed->ok())->toBeTrue($changed->reason ?? '');

    ($this->erase)($this->novak);

    expect(($this->entries)())->toBe([$kept])
        ->and(($this->inputs)())->not->toContain('Novák')->toContain('pletivo');
});

it('u zakázky přepsané na jiného zmizí záznamy z doby vymazaného i ty, které o něm jsou, a výmaz nespadne na vazbách', function () {
    $job = Jobs::create($this->company, $this->novak, 'Vrata');
    $gone = [
        'z jeho doby, bez vazby' => ($this->note)('Novák chce zelenou', [], $job),
        'z jeho doby, s vazbami' => ($this->note)('Novák a Soused chtějí branku', [$this->novak, $this->neighbour], $job),
        // Nikoho vymazaného nejmenuje, smaže se podle doby. Vazba na souseda ji nesmí držet.
        'z jeho doby, o jiném' => ($this->note)('klíče má Soused', [$this->neighbour], $job),
    ];
    $changed = ($this->run)(new ChangeJobCustomer($job, $this->neighbour, Jobs::load($this->company, $job)->version));
    expect($changed->ok())->toBeTrue($changed->reason ?? '');
    $gone['po přepsání, s vazbou'] = ($this->note)('Novák půjčí míchačku', [$this->novak], $job);
    $kept = [($this->note)('pletivo', [], $job), ($this->note)('Soused chce hnědou', [$this->neighbour], $job)];

    expect(CompanyContext::run($this->company->id, fn () => (new NotebookEntrySubject)->idsOfPersons([$this->novak])))->toEqualCanonicalizing(array_values($gone));

    ($this->erase)($this->novak);

    expect(($this->entries)())->toEqualCanonicalizing($kept)
        ->and(CompanyActions::count($this->company, 'notebook_entry_people'))->toBe(1)
        ->and(($this->inputs)())->not->toContain('Novák')->not->toContain('klíče má Soused')->toContain('pletivo')->toContain('Soused chce hnědou');
});

it('připomínka záznamu o člověku patří k jeho oznámením, připomínka cizího ne', function () {
    $entry = ($this->note)('zavolat Novákovi', [$this->novak]);
    ($this->note)('zavolat Sousedovi', [$this->neighbour]);

    expect(CompanyContext::run($this->company->id, fn () => (new NotebookEntrySubject)->idsOfPersons([$this->novak])))->toBe([$entry]);
});

it('k vymazanému se nic nezapíše a text ve vstupu příkazu nezůstane; cizí nebo neznámý člověk je 404', function () {
    ($this->erase)($this->novak);

    expect(($this->add)('Novák chce plot', [$this->neighbour, $this->novak])->rejectionCode(''))->toBe(UnmergedPerson::ERASED)
        ->and(($this->entries)())->toBe([])
        ->and(($this->inputs)())->not->toContain('Novák');
    $foreign = People::create($this->other, 'Karel Novák', '+420777000111');
    foreach ([$foreign, (string) Str::uuid7()] as $id) {
        expect(fn () => ($this->add)('Novák chce plot', [$id]))->toThrow(ModelNotFoundException::class);
    }
    expect(($this->entries)())->toBe([])
        ->and(($this->add)('plot', array_fill(0, AddNotebookEntry::PEOPLE_LIMIT + 1, $this->neighbour))->rejectionCode(''))->toBe('too_many_people');
});

it('zápis o vymazaném nebo k jeho zakázce s chybnou hodnotou skončí na vymazaném a text ve vstupu nezůstane', function (bool $byJob) {
    $job = $byJob ? Jobs::create($this->company, $this->novak, 'Plot') : null;
    ($this->erase)($this->novak);

    $result = ($this->run)(new AddNotebookEntry('Nápady', 'Novák chce plot', null, null, $job, 'conversation', now()->subHour()->toImmutable(), personIds: $byJob ? [] : [$this->novak]));

    expect($result->rejectionCode(''))->toBe(UnmergedPerson::ERASED)
        ->and(($this->inputs)())->toContain('"text":null')->not->toContain('Novák');
})->with(['člověk' => false, 'zakázka' => true]);

it('výmaz najde vstup odmítnutého pokusu podle lidí a vstup opakovaného zápisu o jiném člověku podle záznamu', function () {
    // Jen podle lidí: pokus neprošel, žádný záznam nemá, a vymazaný je v něm až druhý.
    $refused = ($this->run)(new AddNotebookEntry('Nápady', 'Novák chce vrata', null, null, null, 'conversation', now()->subHour()->toImmutable(), personIds: [$this->neighbour, $this->novak]));
    expect($refused->rejectionCode(''))->toBe('reminder_in_past');
    // Jen podle záznamu: druhý zápis téže věci jmenuje jen souseda.
    $entry = ($this->note)('Novák chce plot', [$this->novak]);
    expect(($this->add)('Novák chce plot', [$this->neighbour])->data)->toMatchArray(['entry_id' => $entry, 'outcome' => AddNotebookEntry::ALREADY_OPEN]);
    ($this->note)('Soused chce pergolu', [$this->neighbour]);
    expect(substr_count(($this->inputs)(), 'chce plot'))->toBe(2)->and(($this->inputs)())->toContain('chce vrata');

    ($this->erase)($this->novak);

    expect(($this->inputs)())->not->toContain('chce vrata')->not->toContain('chce plot')->toContain('Soused chce pergolu');
});

it('tatáž otevřená věc o dalším člověku: záznam zůstane jeden a je o obou, potřetí se nic nezmění', function () {
    $entry = ($this->note)('zavolat kvůli plotu', [$this->novak]);
    $version = fn (): int => CompanyContext::run($this->company->id, fn () => NotebookEntry::query()->findOrFail($entry)->version);

    $second = ($this->add)('Zavolat kvůli plotu', [$this->neighbour]);

    expect($second->data)->toMatchArray(['entry_id' => $entry, 'outcome' => AddNotebookEntry::ALREADY_OPEN, 'people_added' => true])
        ->and(($this->about)($entry))->toEqualCanonicalizing([$this->novak, $this->neighbour])
        ->and($version())->toBe(2);

    expect(($this->add)('zavolat kvůli plotu', [$this->neighbour])->data)->not->toHaveKey('people_added')
        ->and(($this->add)('zavolat kvůli plotu', [])->data)->not->toHaveKey('people_added')
        ->and($version())->toBe(2);
});
