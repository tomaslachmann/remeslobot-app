<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Notebook\Actions\AddNotebookEntry;
use App\Domain\Notebook\Actions\ChangeNotebookEntryState;
use App\Domain\Notebook\NotebookEntry;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\CheckConstraints;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Záznamy Zápisníku (#299): akce zapsat a změnit stav, izolace firem (ADR 0038) a databázové pojistky. Zápis smí
 * jen vlastník firmy (nebo parťák za něj), zákazník nikdy; zrušení je stav, ne smazání.
 */

/** Vlastník firmy jako aktér akce. */
function notebookOwner(Company $company): Actor
{
    $user = Companies::user();
    Companies::addMember($company, $user);

    return Actor::tradesman($company->id, $user->id);
}

function notebookAdd(Company $company, Actor $actor, string $text = 'silikon', string $list = 'Nákup', array $more = []): Result
{
    return CompanyActions::run($company, new AddNotebookEntry($list, $text, $more['quantity'] ?? null, $more['unit'] ?? null, $more['job'] ?? null, $more['origin'] ?? 'conversation'), actor: $actor);
}

function notebookRow(Company $company, string $id): object
{
    return CompanyContext::run($company->id, fn () => DB::table('notebook_entries')->where('id', $id)->first());
}

it('nový záznam je otevřený, verze 1, seznam i text bez okolních mezer, množství s jednotkou strukturovaně', function () {
    $company = Companies::create('Hájek podlahy');
    $actor = notebookOwner($company);

    $result = notebookAdd($company, $actor, '  silikon bílý ', ' Nákup ', ['quantity' => 2.5, 'unit' => Unit::Piece]);
    $row = notebookRow($company, $result->data['entry_id']);

    expect($result->ok())->toBeTrue()
        ->and($result->data['outcome'])->toBe(AddNotebookEntry::ADDED)
        ->and([$row->list, $row->text, $row->state, $row->origin, (int) $row->version, $row->job_id])->toBe(['Nákup', 'silikon bílý', 'open', 'conversation', 1, null])
        ->and([(float) $row->quantity, $row->unit])->toBe([2.5, 'piece'])
        ->and(CompanyContext::run($company->id, fn () => NotebookEntry::query()->findOrFail($row->id)->amount()))->toBe('2,5 ks');
});

it('stejný otevřený záznam znovu se nezapíše, ani s jinou velikostí písmen; seznam se drží dosavadního jména', function () {
    $company = Companies::create('Hájek podlahy');
    $actor = notebookOwner($company);
    $first = notebookAdd($company, $actor, 'Silikon', 'Nákup');

    $again = notebookAdd($company, $actor, 'silikon', 'nákup');
    $other = notebookAdd($company, $actor, 'tmel', 'nákup');

    expect($again->data)->toEqual(['entry_id' => $first->data['entry_id'], 'outcome' => AddNotebookEntry::ALREADY_OPEN, 'amount_differs' => false, 'reminder_differs' => false])
        ->and(notebookRow($company, $other->data['entry_id'])->list)->toBe('Nákup')
        ->and(CompanyActions::count($company, 'notebook_entries'))->toBe(2);
});

it('stejná otevřená věc s jiným množstvím: záznam zůstane a výsledek to nese (amount_differs)', function () {
    $company = Companies::create('Hájek podlahy');
    $actor = notebookOwner($company);
    $first = notebookAdd($company, $actor, 'silikon', 'Nákup', ['quantity' => 2.0, 'unit' => Unit::Piece]);

    $other = notebookAdd($company, $actor, 'silikon', 'Nákup', ['quantity' => 5.0, 'unit' => Unit::Piece]);
    $otherUnit = notebookAdd($company, $actor, 'silikon', 'Nákup', ['quantity' => 2.0, 'unit' => Unit::Package]);
    $same = notebookAdd($company, $actor, 'silikon', 'Nákup', ['quantity' => 2.0, 'unit' => Unit::Piece]);
    $none = notebookAdd($company, $actor);

    expect([$other->data['amount_differs'], $otherUnit->data['amount_differs'], $same->data['amount_differs'], $none->data['amount_differs']])->toBe([true, true, false, false])
        ->and($other->data['entry_id'])->toBe($first->data['entry_id'])
        ->and((float) notebookRow($company, $first->data['entry_id'])->quantity)->toBe(2.0)
        ->and(CompanyActions::count($company, 'notebook_entries'))->toBe(1);
});

it('unikátní index: tatáž otevřená věc se nedá vložit podruhé ani mimo akci (souběh), odškrtnutá a jiná zakázka ano', function () {
    $company = Companies::create('Hájek podlahy');
    $actor = notebookOwner($company);
    $job = Jobs::create($company, People::create($company, 'Jan Novák', '+420777000001'));
    $first = notebookAdd($company, $actor, 'Silikon', 'Nákup')->data['entry_id'];
    $row = ['id' => (string) Str::uuid7(), 'company_id' => $company->id, 'list' => 'nákup', 'text' => 'silikon', 'origin' => 'conversation', 'state' => 'open', 'created_at' => now(), 'updated_at' => now()];
    $insert = fn (array $with) => CompanyActions::run($company, new InsertRow('notebook_entries', [...$row, 'id' => (string) Str::uuid7(), ...$with]));

    expect(fn () => $insert([]))->toThrow(QueryException::class, 'notebook_entries_open_unique')
        ->and(fn () => $insert(['job_id' => $job]))->not->toThrow(QueryException::class)
        ->and(fn () => $insert(['state' => 'done']))->not->toThrow(QueryException::class)
        ->and(notebookRow($company, $first)->state)->toBe('open');
});

it('vrátit odškrtnutý záznam, když už je tatáž věc otevřená, se odmítne (index) a záznam zůstane hotový', function () {
    $company = Companies::create('Hájek podlahy');
    $actor = notebookOwner($company);
    $done = notebookAdd($company, $actor)->data['entry_id'];
    CompanyActions::run($company, new ChangeNotebookEntryState($done, NotebookEntry::DONE), actor: $actor);
    notebookAdd($company, $actor);

    $reopen = CompanyActions::run($company, new ChangeNotebookEntryState($done, NotebookEntry::OPEN), actor: $actor);

    expect($reopen->ok())->toBeFalse()
        ->and($reopen->rejectionCode('x'))->toBe('already_open')
        ->and(notebookRow($company, $done)->state)->toBe('done');
});

it('stejný text u jiné zakázky nebo jiného seznamu je nový záznam; odškrtnutý se zapíše znovu', function () {
    $company = Companies::create('Hájek podlahy');
    $actor = notebookOwner($company);
    $job = Jobs::create($company, People::create($company, 'Jan Novák', '+420777000001'));
    $plain = notebookAdd($company, $actor);
    notebookAdd($company, $actor, 'silikon', 'Nákup', ['job' => $job]);
    notebookAdd($company, $actor, 'silikon', 'Půjčovna');
    CompanyActions::run($company, new ChangeNotebookEntryState($plain->data['entry_id'], NotebookEntry::DONE), actor: $actor);

    $afterDone = notebookAdd($company, $actor);

    expect($afterDone->data['outcome'])->toBe(AddNotebookEntry::ADDED)
        ->and(CompanyActions::count($company, 'notebook_entries'))->toBe(4);
});

it('změna stavu: odškrtnout, vrátit, zrušit; zrušený řádek zůstává a jde vrátit; verze roste jen při změně', function () {
    $company = Companies::create('Hájek podlahy');
    $actor = notebookOwner($company);
    $id = notebookAdd($company, $actor)->data['entry_id'];
    $change = fn (string $state): Result => CompanyActions::run($company, new ChangeNotebookEntryState($id, $state), actor: $actor);

    $done = $change(NotebookEntry::DONE);
    $doneAgain = $change(NotebookEntry::DONE);
    $cancelled = $change(NotebookEntry::CANCELLED);
    $reopened = $change(NotebookEntry::OPEN);

    expect($done->data)->toEqual(['entry_id' => $id, 'outcome' => ChangeNotebookEntryState::CHANGED, 'state' => 'done', 'previous_state' => 'open'])
        ->and($doneAgain->data['outcome'])->toBe(ChangeNotebookEntryState::UNCHANGED)
        ->and($cancelled->data['previous_state'])->toBe('done')
        ->and($reopened->data['state'])->toBe('open')
        ->and(CompanyActions::count($company, 'notebook_entries'))->toBe(1)
        ->and((int) notebookRow($company, $id)->version)->toBe(4);
});

it('neplatný vstup se odmítne s důvodem a nic se nezapíše', function (array $input, string $code) {
    $company = Companies::create('Hájek podlahy');
    $actor = notebookOwner($company);

    $result = CompanyActions::run($company, new AddNotebookEntry(...[...['list' => 'Nákup', 'text' => 'silikon', 'quantity' => null, 'unit' => null, 'jobId' => null, 'origin' => 'conversation'], ...$input]), actor: $actor);

    expect($result->ok())->toBeFalse()
        ->and($result->rejectionCode('x'))->toBe($code)
        ->and(CompanyActions::count($company, 'notebook_entries'))->toBe(0);
})->with([
    'prázdný seznam' => [['list' => '  '], 'invalid_list'],
    'dlouhý seznam' => [['list' => str_repeat('š', 61)], 'invalid_list'],
    'prázdný text' => [['text' => ' '], 'invalid_text'],
    'dlouhý text' => [['text' => str_repeat('š', 301)], 'invalid_text'],
    'nulové množství' => [['quantity' => 0.0], 'invalid_quantity'],
    'záporné množství' => [['quantity' => -1.0], 'invalid_quantity'],
    'množství nad sloupec' => [['quantity' => 1.0E12], 'invalid_quantity'],
    'jednotka bez množství' => [['unit' => Unit::Piece], 'unit_without_quantity'],
    'neznámý původ' => [['origin' => 'photo'], 'invalid_origin'],
]);

it('neplatný stav se odmítne a záznam zůstane', function () {
    $company = Companies::create('Hájek podlahy');
    $actor = notebookOwner($company);
    $id = notebookAdd($company, $actor)->data['entry_id'];

    $result = CompanyActions::run($company, new ChangeNotebookEntryState($id, 'deleted'), actor: $actor);

    expect($result->rejectionCode('x'))->toBe('invalid_state')
        ->and(notebookRow($company, $id)->state)->toBe('open');
});

it('smí jen vlastník: člen firmy ani zákazník nezapíše ani nezmění', function () {
    $company = Companies::create('Hájek podlahy');
    $owner = notebookOwner($company);
    $id = notebookAdd($company, $owner)->data['entry_id'];
    $member = Companies::user();
    Companies::addMember($company, $member, 'member');
    $customer = Actor::customerLink($company->id, People::create($company, 'Jan Novák', '+420777000001'));

    $memberAdd = notebookAdd($company, Actor::tradesman($company->id, $member->id), 'tmel');
    $memberChange = CompanyActions::run($company, new ChangeNotebookEntryState($id, NotebookEntry::DONE), actor: Actor::tradesman($company->id, $member->id));
    $customerAdd = notebookAdd($company, $customer, 'tmel');
    $customerChange = CompanyActions::run($company, new ChangeNotebookEntryState($id, NotebookEntry::DONE), actor: $customer);

    expect([$memberAdd->ok(), $memberChange->ok(), $customerAdd->ok(), $customerChange->ok()])->toBe([false, false, false, false])
        ->and($memberAdd->rejectionCode('x'))->toBe('owner_required')
        ->and(CompanyActions::count($company, 'notebook_entries'))->toBe(1)
        ->and(notebookRow($company, $id)->state)->toBe('open');
});

it('izolace firem: zakázku cizí firmy záznam nepřijme a cizí záznam akce nevidí (404)', function () {
    [$a, $b] = Companies::two();
    $actorA = notebookOwner($a);
    $foreignJob = Jobs::create($b, People::create($b, 'Petr Dvořák', '+420777000002'));
    $foreignEntry = notebookAdd($b, notebookOwner($b))->data['entry_id'];

    expect(fn () => notebookAdd($a, $actorA, 'silikon', 'Nákup', ['job' => $foreignJob]))->toThrow(ModelNotFoundException::class)
        ->and(fn () => CompanyActions::run($a, new ChangeNotebookEntryState($foreignEntry, NotebookEntry::DONE), actor: $actorA))->toThrow(ModelNotFoundException::class)
        ->and(fn () => CompanyActions::run($a, new ChangeNotebookEntryState('neni-uuid', NotebookEntry::DONE), actor: $actorA))->toThrow(ModelNotFoundException::class)
        ->and(CompanyActions::count($a, 'notebook_entries'))->toBe(0)
        ->and(notebookRow($b, $foreignEntry)->state)->toBe('open');
});

it('izolace firem: firma B záznamy firmy A nevidí; RLS nepustí zápis s cizí firmou ani mimo akci', function () {
    [$a, $b] = Companies::two();
    $row = fn (string $company) => ['id' => (string) Str::uuid7(), 'company_id' => $company, 'list' => 'Nákup', 'text' => 'silikon', 'origin' => 'conversation', 'state' => 'open', 'created_at' => now(), 'updated_at' => now()];
    notebookAdd($a, notebookOwner($a));

    expect(CompanyActions::count($a, 'notebook_entries'))->toBe(1)
        ->and(CompanyActions::count($b, 'notebook_entries'))->toBe(0)
        ->and(fn () => CompanyActions::run($b, new InsertRow('notebook_entries', $row($a->id))))->toThrow(QueryException::class, 'row-level security')
        ->and(fn () => CompanyContext::run($a->id, fn () => DB::table('notebook_entries')->insert($row($a->id))))->toThrow(QueryException::class);
});

it('CHECKy drží stejné hodnoty jako kód a databáze odmítne neplatný řádek i mimo akci', function (array $overrides, string $constraint) {
    $company = Companies::create('Hájek podlahy');
    $row = ['id' => (string) Str::uuid7(), 'company_id' => $company->id, 'list' => 'Nákup', 'text' => 'silikon', 'origin' => 'conversation', 'state' => 'open', 'created_at' => now(), 'updated_at' => now()];

    expect(fn () => CompanyActions::run($company, new InsertRow('notebook_entries', [...$row, ...$overrides])))->toThrow(QueryException::class, $constraint);
})->with([
    'neznámý stav' => [['state' => 'deleted'], 'notebook_entries_state_check'],
    'neznámý původ' => [['origin' => 'photo'], 'notebook_entries_origin_check'],
    'neznámá jednotka' => [['quantity' => 1, 'unit' => 'bm'], 'notebook_entries_unit_check'],
    'prázdný seznam' => [['list' => ' '], 'notebook_entries_text_check'],
    'prázdný text' => [['text' => ' '], 'notebook_entries_text_check'],
    'nulové množství' => [['quantity' => 0], 'notebook_entries_quantity_check'],
    'jednotka bez množství' => [['unit' => 'piece'], 'notebook_entries_quantity_check'],
]);

it('CHECK stavu, původu a jednotky je v souladu s výčty v kódu', function () {
    expect(CheckConstraints::values('notebook_entries_state_check'))->toEqualCanonicalizing(NotebookEntry::STATES)
        ->and(CheckConstraints::values('notebook_entries_origin_check'))->toEqualCanonicalizing(NotebookEntry::ORIGINS)
        ->and(CheckConstraints::values('notebook_entries_unit_check'))->toEqualCanonicalizing(Unit::values());
});
