<?php

use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Quotes;

it('cizí nabídku žádná akce nepřečte ani nezmění: vrátí 404', function (Closure $action) {
    [$a, $b] = Companies::two();
    $id = Quotes::create($a);
    $job = Quotes::load($a, $id)->job_id;
    expect(fn () => CompanyActions::run($b, $action($id, $job)))->toThrow(ModelNotFoundException::class)
        ->and(fn () => Quotes::load($b, $id))->toThrow(ModelNotFoundException::class);
})->with([
    'založení u cizí zakázky' => [fn ($id, $job) => new CreateQuote($job, Quotes::content())],
    'editace' => [fn ($id, $job) => new EditQuote($id, 1, Quotes::content())],
    'odeslání' => [fn ($id, $job) => new SendQuote($id, 1)],
]);

it('RLS skryje všechny nové tabulky cizí firmě i bez kontextu', function (string $table) {
    [$a, $b] = Companies::two();
    Quotes::create($a);
    expect(CompanyActions::count($a, $table))->toBe(1)
        ->and(CompanyActions::count($b, $table))->toBe(0)
        ->and(DB::table($table)->count())->toBe(0);
    $rls = DB::selectOne('select relrowsecurity, relforcerowsecurity from pg_class where relname = ?', [$table]);
    expect($rls->relrowsecurity)->toBeTrue()->and($rls->relforcerowsecurity)->toBeTrue();
})->with(['quotes', 'quote_revisions', 'quote_lines']);

it('složený klíč odmítne vazbu na zakázku cizí firmy', function () {
    [$a, $b] = Companies::two();
    $id = Quotes::create($b);
    $job = Quotes::load($b, $id)->job_id;
    expect(fn () => CompanyActions::run($a, new RunStatement('insert into quotes (id, company_id, job_id) values (?, ?, ?)', [(string) Str::uuid7(), $a->id, $job])))
        ->toThrow(QueryException::class, 'foreign key');
});

it('složený klíč odmítne verzi u nabídky cizí firmy', function () {
    [$a, $b] = Companies::two();
    $id = Quotes::create($b);
    expect(fn () => CompanyActions::run($a, new RunStatement("insert into quote_revisions (id, company_id, quote_id, revision_no, price_basis, currency, taxable_date, payment_method, totals) values (?, ?, ?, 1, 'net', 'CZK', '2026-11-05', 'cashless', '{}')", [(string) Str::uuid7(), $a->id, $id])))
        ->toThrow(QueryException::class, 'foreign key');
});

it('položka nemůže patřit verzi cizí firmy', function () {
    [$a, $b] = Companies::two();
    $aId = Quotes::create($a);
    $bId = Quotes::create($b);
    $revisionA = Quotes::revision($a, $aId)->id;
    $revisionB = Quotes::revision($b, $bId)->id;
    expect(fn () => CompanyActions::run($a, new RunStatement('insert into quote_lines select gen_random_uuid(), company_id, ?::uuid, position, name, quantity, unit, unit_price, currency, vat_code, vat_mode, vat_rate_bp, origin from quote_lines where revision_id = ?', [$revisionB, $revisionA])))
        ->toThrow(QueryException::class, 'quote_revision_not_found');
});

it('mimo Actions::run nelze měnit data nabídky ani v kontextu správné firmy', function (string $table, string $assignment) {
    $company = Companies::create('Hájek');
    Quotes::create($company);
    expect(fn () => CompanyContext::run($company->id, fn () => DB::statement("update {$table} set {$assignment}")))
        ->toThrow(QueryException::class, 'row-level security');
})->with([
    ['quotes', "state = 'draft'"],
    ['quote_revisions', "totals = '{}'"],
    ['quote_lines', "name = 'Změna'"],
]);

it('bez firemního kontextu nelze vložit řádek do žádné nové tabulky', function (string $table) {
    $company = Companies::create('Hájek');
    Quotes::create($company);
    $row = CompanyContext::run($company->id, fn () => (array) DB::table($table)->first());
    $row['id'] = (string) Str::uuid7();
    expect(fn () => DB::table($table)->insert($row))->toThrow(QueryException::class);
})->with(['quotes', 'quote_revisions', 'quote_lines']);
