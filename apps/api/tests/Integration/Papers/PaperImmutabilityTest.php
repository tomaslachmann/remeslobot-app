<?php

use App\Domain\Actions\Actor;
use App\Domain\Papers\Actions\CreatePaper;
use App\Domain\Papers\Actions\DiscardPaper;
use App\Domain\Papers\Actions\EditPaper;
use App\Domain\Papers\Content\PaperContent;
use App\Domain\Papers\Paper;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CheckConstraints;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Pojistky dokumentu v databázi (#2285): neměnné verze, zamčený a zahozený dokument, oddělení firem. Zámek zapíše až
 * podpis (#2289), tady ho nastaví přímý příkaz SQL.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->company = Companies::create('Hájek');
    $this->customer = People::create($this->company, 'Jana Nováková', '+420602555111');
    $this->job = Jobs::create($this->company, $this->customer);
    $this->tradesman = Actor::tradesman($this->company->id, (string) Str::uuid7());
    $this->id = CompanyActions::string(CompanyActions::run($this->company, new CreatePaper($this->job, null, 'Dopis', [
        ['type' => 'paragraph', 'slots' => ['text' => 'Dobrý den.']],
    ]), actor: $this->tradesman)->data['paper_id'] ?? null, 'Dokument nevznikl.');
    $this->sql = fn (string $sql, array $bindings = []) => CompanyActions::run($this->company, new RunStatement($sql, $bindings));
    $this->copyVersion = fn () => ($this->sql)(
        'insert into paper_versions (id, company_id, paper_id, number, title, content, parties, signers, content_sha256, invocation_id, created_at)
            select ?, company_id, paper_id, 2, title, content, parties, signers, content_sha256, invocation_id, now() from paper_versions where paper_id = ?',
        [(string) Str::uuid7(), $this->id],
    );
});

it('hotovou verzi databáze nezmění', function (string $change) {
    expect(fn () => ($this->sql)("update paper_versions set {$change} where paper_id = ?", [$this->id]))->toThrow(QueryException::class, 'paper_version_is_immutable');
})->with(["title = 'Jinak'", "content = '[{}]'::jsonb", 'number = 5']);

it('zamčený dokument odmítne úpravu i zahození a databáze změnu ani další verzi nepustí', function () {
    ($this->sql)('update papers set locked_at = now() where id = ?', [$this->id]);

    expect(CompanyActions::run($this->company, new EditPaper($this->id, 1, title: 'Jinak'), actor: $this->tradesman)->data['code'] ?? null)->toBe(Paper::LOCKED)
        ->and(CompanyActions::run($this->company, new DiscardPaper($this->id, 1), actor: $this->tradesman)->data['code'] ?? null)->toBe(Paper::LOCKED)
        ->and(fn () => ($this->sql)("update papers set title = 'Jinak' where id = ?", [$this->id]))->toThrow(QueryException::class, 'locked_paper_is_immutable')
        ->and(fn () => ($this->sql)('update papers set locked_at = null where id = ?', [$this->id]))->toThrow(QueryException::class, 'locked_paper_is_immutable')
        ->and(fn () => ($this->sql)('update papers set discarded_at = now() where id = ?', [$this->id]))->toThrow(QueryException::class, 'papers_discarded_check')
        ->and($this->copyVersion)->toThrow(QueryException::class, 'locked_paper_version_is_immutable')
        ->and(fn () => ($this->sql)('delete from paper_versions where paper_id = ?', [$this->id]))->toThrow(QueryException::class, 'locked_paper_version_is_immutable')
        ->and(fn () => ($this->sql)('delete from papers where id = ?', [$this->id]))->toThrow(QueryException::class, 'locked_paper_is_immutable');
});

it('zamčený dokument databáze převede jen na člověka, do kterého se jeho člověk sloučil', function () {
    $into = People::create($this->company, 'Jana Horáková', '+420602555222');
    $other = People::create($this->company, 'Petr Dvořák', '+420602555333');
    $id = CompanyActions::string(CompanyActions::run($this->company, new CreatePaper(null, $this->customer, 'Dopis', [
        ['type' => 'paragraph', 'slots' => ['text' => 'Dobrý den.']],
    ]), actor: $this->tradesman)->data['paper_id'] ?? null, 'Dokument nevznikl.');
    ($this->sql)('update papers set locked_at = now() where id = ?', [$id]);
    $move = fn (string $person, string $title = 'Dopis') => ($this->sql)('update papers set person_id = ?, title = ? where id = ?', [$person, $title, $id]);

    expect(fn () => $move($into))->toThrow(QueryException::class, 'locked_paper_is_immutable');
    // Jen řádek sloučení, ne `MergePersons`: krok sloučení dokumentů (#2297) by dokument převedl sám.
    DB::connection(Connections::OWNER)->table('person_merges')->insert(['id' => (string) Str::uuid7(), 'company_id' => $this->company->id, 'from_person_id' => $this->customer, 'into_person_id' => $into, 'merged_by' => $this->tradesman->id, 'created_at' => now(), 'updated_at' => now()]);

    expect(fn () => $move($other))->toThrow(QueryException::class, 'locked_paper_is_immutable')
        ->and(fn () => $move($into, 'Jinak'))->toThrow(QueryException::class, 'locked_paper_is_immutable');
    $move($into);
    expect(CompanyContext::run($this->company->id, fn () => Paper::query()->findOrFail($id))->person_id)->toBe($into);
});

it('podepsat jde jen zamčený dokument a podpis se pak nemění', function () {
    expect(fn () => ($this->sql)('update papers set signed_at = now() where id = ?', [$this->id]))->toThrow(QueryException::class, 'papers_signed_check');
    ($this->sql)('update papers set locked_at = now() where id = ?', [$this->id]);
    ($this->sql)('update papers set signed_at = now() where id = ?', [$this->id]);

    expect(fn () => ($this->sql)('update papers set signed_at = null where id = ?', [$this->id]))->toThrow(QueryException::class, 'locked_paper_is_immutable');
});

it('zahozený dokument databáze neobnoví a další verzi k němu nepustí', function () {
    CompanyActions::run($this->company, new DiscardPaper($this->id, 1), actor: $this->tradesman);

    expect(fn () => ($this->sql)('update papers set discarded_at = null where id = ?', [$this->id]))->toThrow(QueryException::class, 'discarded_paper_is_immutable')
        ->and($this->copyVersion)->toThrow(QueryException::class, 'discarded_paper_takes_no_version');
});

it('dokument nevznikne zamčený a k jiné zakázce ho databáze nepřesune', function () {
    $otherJob = Jobs::create($this->company, $this->customer);

    expect(fn () => ($this->sql)("insert into papers (id, company_id, job_id, title, locked_at) values (?, ?, ?, 'Dopis', now())", [(string) Str::uuid7(), $this->company->id, $this->job]))
        ->toThrow(QueryException::class, 'paper_must_start_open')
        ->and(fn () => ($this->sql)('update papers set job_id = ? where id = ?', [$otherJob, $this->id]))->toThrow(QueryException::class, 'paper_identity_is_immutable');
});

it('databáze zná stejné podepisující strany jako kód a odkaz na zakázku jiné firmy odmítne', function () {
    $other = Companies::create('Novák');
    $otherJob = Jobs::create($other, People::create($other, 'Petr Dvořák', '+420602555222'));

    expect(CheckConstraints::jsonValues('paper_versions_signers_check'))->toBe(PaperContent::SIGNERS)
        ->and(fn () => ($this->sql)("insert into papers (id, company_id, job_id, title) values (?, ?, ?, 'Dopis')", [(string) Str::uuid7(), $this->company->id, $otherJob]))
        ->toThrow(QueryException::class, 'foreign key');
});

it('RLS skryje dokumenty a verze cizí firmě i bez kontextu', function (string $table) {
    $other = Companies::create('Novák');

    expect(CompanyActions::count($this->company, $table))->toBe(1)
        ->and(CompanyActions::count($other, $table))->toBe(0)
        ->and(DB::table($table)->count())->toBe(0);
    $rls = DB::selectOne('select relrowsecurity, relforcerowsecurity from pg_class where relname = ?', [$table]);
    expect($rls->relrowsecurity)->toBeTrue()->and($rls->relforcerowsecurity)->toBeTrue();
})->with(['papers', 'paper_versions']);
